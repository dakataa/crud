<?php

namespace Dakataa\Crud\Tests\Controller;

use Dakataa\Crud\Attribute\Action;
use Dakataa\Crud\Attribute\Entity;
use Dakataa\Crud\Attribute\Resolver\ActionAccessGrantedResolver;
use Dakataa\Crud\Controller\AbstractCrudController;
use Dakataa\Crud\Controller\CrudServiceContainer;
use Dakataa\Crud\Security\SecuritySubject;
use Dakataa\Crud\Service\CrudContext;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Validation;

class BatchAccessTest extends TestCase
{
	#[DataProvider('batchActions')]
	public function testEveryObjectIsAuthorizedBeforeTheHandlerRuns(string $actionName, bool $granted): void
	{
		$request = $this->request($actionName);
		$objects = [new BatchEntity(1), new BatchEntity(2)];
		$checked = [];
		$checker = $this->createMock(AuthorizationCheckerInterface::class);
		$checker->expects(self::exactly(2))->method('isGranted')->willReturnCallback(
			function (string $permission, SecuritySubject $subject) use ($objects, &$checked, $actionName, $granted): bool {
				self::assertSame($actionName === 'delete' ? 'remove-record' : 'archive-record', $permission);
				self::assertSame($objects[count($checked)], $subject->object);
				$checked[] = $subject->object;
				return $granted || $subject->object === $objects[0];
			},
		);
		$manager = $this->createMock(EntityManagerInterface::class);
		$deletes = $granted && $actionName === 'delete';
		$manager->expects($deletes ? self::exactly(2) : self::never())->method('remove')
			->willReturnCallback(function () use (&$checked, $objects): void {
				self::assertSame($objects, $checked);
			});
		$manager->expects($deletes ? self::once() : self::never())->method('flush');
		$controller = $this->controller($request, $objects, $manager, $checker);
		if (!$granted) {
			try {
				$controller->submitBatch($request);
				self::fail('A denied object must reject the whole batch.');
			} catch (AccessDeniedException) {
				self::assertSame([], $controller->archived);
			}
			return;
		}
		$result = $controller->submitBatch($request);
		self::assertSame($objects, $checked);
		if ($actionName === 'archive') {
			self::assertSame($objects, $controller->archived);
			self::assertInstanceOf(Response::class, $result);
			self::assertSame('Archived', $result->getContent());
		} else {
			self::assertInstanceOf(FormInterface::class, $result);
		}
	}

	public static function batchActions(): iterable
	{
		foreach (['delete', 'archive'] as $action) {
			foreach ([true, false] as $granted) {
				yield "$action ".($granted ? 'allowed' : 'denied') => [$action, $granted];
			}
		}
	}

	public function testUnconfiguredActionIsRejectedBeforeLoadingObjects(): void
	{
		$request = $this->request('delete');
		$manager = $this->createMock(EntityManagerInterface::class);
		$manager->expects(self::never())->method('getRepository');
		$manager->expects(self::never())->method('remove');
		$manager->expects(self::never())->method('flush');
		$checker = $this->createMock(AuthorizationCheckerInterface::class);
		$checker->expects(self::never())->method('isGranted');
		$controller = $this->controller($request, [], $manager, $checker, queryExpected: false);
		$controller->availableActions = [];
		$this->expectException(AccessDeniedException::class);
		$controller->submitBatch($request);
	}

	public function testActionResolverCanRejectACustomBatchBeforeItRuns(): void
	{
		$request = $this->request('archive');
		$checker = $this->createStub(AuthorizationCheckerInterface::class);
		$checker->method('isGranted')->willReturn(true);
		$manager = $this->createMock(EntityManagerInterface::class);
		$manager->expects(self::never())->method('remove');
		$manager->expects(self::never())->method('flush');
		$controller = $this->controller($request, [new BatchEntity(1)], $manager, $checker);
		$controller->allowArchive = false;
		$this->expectException(AccessDeniedException::class);
		try {
			$controller->submitBatch($request);
		} finally {
			self::assertSame([], $controller->archived);
		}
	}

	public function testNoMatchingObjectsDoesNotDeleteOrFlush(): void
	{
		$request = $this->request('delete');
		$manager = $this->createMock(EntityManagerInterface::class);
		$manager->expects(self::never())->method('remove');
		$manager->expects(self::never())->method('flush');
		$checker = $this->createMock(AuthorizationCheckerInterface::class);
		$checker->expects(self::never())->method('isGranted');
		$result = $this->controller($request, [], $manager, $checker)->submitBatch($request);
		self::assertInstanceOf(FormInterface::class, $result);
	}

	private function request(string $action): Request
	{
		return new Request(request: ['batch_batch_entity' => ['ids' => ['1', '2'], 'method' => $action]],
			attributes: ['_controller' => BatchController::class.'::list'], server: ['REQUEST_METHOD' => 'POST']);
	}

	private function controller(Request $request, array $objects, EntityManagerInterface $manager, AuthorizationCheckerInterface $checker, bool $queryExpected = true): BatchController
	{
		$controller = new BatchController();
		$controller->availableActions = [new Action('delete', permission: 'remove-record'), new Action('archive', permission: 'archive-record')];
		$metadata = new ClassMetadata(BatchEntity::class);
		$metadata->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);
		$manager->method('getClassMetadata')->willReturn($metadata);
		if ($queryExpected) {
			$query = $this->createStub(Query::class);
			$query->method('setParameters')->willReturnSelf();
			$query->method('setFirstResult')->willReturnSelf();
			$query->method('setMaxResults')->willReturnSelf();
			$query->method('getResult')->willReturn($objects);
			$manager->method('createQuery')->willReturn($query);
			$repository = $this->createStub(EntityRepository::class);
			$repository->method('createQueryBuilder')->willReturn((new QueryBuilder($manager))->select('a')->from(BatchEntity::class, 'a'));
			$manager->method('getRepository')->willReturn($repository);
		}
		$parameters = $this->createStub(ParameterBagInterface::class);
		$parameters->method('get')->willReturn(false);
		$services = (new ReflectionClass(CrudServiceContainer::class))->newInstanceWithoutConstructor();
		$services->entityManager = $manager;
		$services->authorizationChecker = $checker;
		$services->parameterBag = $parameters;
		$services->formFactory = Forms::createFormFactoryBuilder()
			->addExtension(new HttpFoundationExtension())
			->addExtension(new ValidatorExtension(Validation::createValidator()))
			->getFormFactory();
		$controller->setServiceContainer($services);
		$controller->setContext(new CrudContext($request));
		return $controller;
	}
}

class BatchEntity
{
	public function __construct(public int $id)
	{
	}
}

#[Entity(BatchEntity::class, batch: true)]
#[ActionAccessGrantedResolver('checkArchiveAccess', actions: ['archive'])]
class BatchController extends AbstractCrudController
{
	public array $availableActions = [];
	public array $archived = [];
	public bool $allowArchive = true;

	public function getActions(Request $request, bool $onlyVisible = false, ?object $object = null): array
	{
		return $this->availableActions;
	}

	public function submitBatch(Request $request): Response|FormInterface|null
	{
		return $this->handleBatch($request);
	}

	protected function batchArchive(Request $request, array $objects): Response
	{
		$this->archived = $objects;
		return new Response('Archived');
	}

	public function checkArchiveAccess(Request $request, Action $action, ?object $object, bool $granted): bool
	{
		return $granted && $this->allowArchive;
	}
}
