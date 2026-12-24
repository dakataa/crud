<?php

namespace Dakataa\Crud\Tests\Controller;

use Dakataa\Crud\Attribute\Action;
use Dakataa\Crud\Attribute\Entity;
use Dakataa\Crud\Attribute\EntityType;
use Dakataa\Crud\Attribute\QueryParameterToFieldMap;
use Dakataa\Crud\Attribute\Resolver\FormSubmitResolver;
use Dakataa\Crud\Controller\AbstractCrudController;
use Dakataa\Crud\Controller\CrudServiceContainer;
use Dakataa\Crud\Security\SecuritySubject;
use Dakataa\Crud\Serializer\CrudSerializer;
use Dakataa\Crud\Service\CrudContext;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Validation;

class ActionAccessTest extends TestCase
{
	#[DataProvider('submissions')]
	public function testFormValidationStopsCallbacksAndPersistence(bool $existing, ?int $selectedProject, bool $allowed): void
	{
		$method = $existing ? 'edit' : 'add';
		$request = $this->request($method, ['workspace_id' => 1], 'POST', ['access' => ['project' => (string) $selectedProject]]);
		$controller = $this->controller($request, $existing, $allowed);
		$response = $existing ? $controller->edit($request, 3) : $controller->add($request);
		self::assertSame($allowed ? 200 : 400, $response->getStatusCode());
		self::assertSame($allowed ? 1 : 0, $controller->submissions);
		self::assertCount(1, $controller->checked, 'Only the standard initial action check belongs to CRUD.');
		self::assertInstanceOf(AccessMember::class, $controller->checked[0]);
	}

	public static function submissions(): iterable
	{
		foreach ([false, true] as $existing) {
			$name = $existing ? 'edit' : 'add';
			yield $name.' permitted relation' => [$existing, 1, true];
			yield $name.' forbidden relation' => [$existing, 2, false];
			yield $name.' invalid form' => [$existing, null, false];
		}
	}

	public function testActualObjectCannotBeReplacedByTheRequestedContext(): void
	{
		$request = $this->request('edit', ['workspace_id' => 1]);
		$controller = $this->controller($request);
		$object = new AccessMember();
		$object->id = 3;
		$object->project = new AccessProject(2);
		self::assertFalse($controller->isActionAccessGranted($request, (new Action('edit', permission: 'edit'))->setMethod('edit'), $object));
		self::assertSame([$object], $controller->checked);
	}

	public function testCreationWithASelectedForbiddenRelationIsDeniedBeforeTheForm(): void
	{
		$request = $this->request('add', ['workspace_id' => 1, 'project_id' => 2]);
		$controller = $this->controller($request);
		$this->expectException(AccessDeniedException::class);
		$controller->add($request);
	}

	public function testCreationChecksTheNewObjectWithoutReplacingItWithAParent(): void
	{
		$request = $this->request('add', ['workspace_id' => 1]);
		$controller = $this->controller($request);
		self::assertSame(200, $controller->add($request)->getStatusCode());
		self::assertCount(1, $controller->checked);
		self::assertInstanceOf(AccessMember::class, $controller->checked[0]);
	}

	private function request(string $method, array $query, string $httpMethod = 'GET', array $body = []): Request
	{
		return new Request($query, $body, ['_controller' => AccessController::class.'::'.$method, '_format' => 'json'], server: ['REQUEST_METHOD' => $httpMethod]);
	}

	private function controller(Request $request, bool $existing = false, bool $persist = false): AccessController
	{
		$controller = new AccessController();
		$metadata = [];
		$manager = $this->createMock(EntityManagerInterface::class);
		$manager->method('getClassMetadata')->willReturnCallback(function (string $class) use (&$metadata) {
			if (!isset($metadata[$class])) {
				$mapping = new ClassMetadata($class);
				$mapping->initializeReflection(new RuntimeReflectionService());
				(new AttributeDriver([]))->loadMetadataForClass($class, $mapping);
				$mapping->wakeupReflection(new RuntimeReflectionService());
				$metadata[$class] = $mapping;
			}
			return $metadata[$class];
		});
		$member = new AccessMember();
		$member->id = $existing ? 3 : null;
		$member->project = $existing ? new AccessProject(1) : null;
		$manager->method('getRepository')->willReturnCallback(function (string $class) use ($member) {
			$repository = $this->createStub(EntityRepository::class);
			$repository->method('find')->willReturnCallback(fn($id) => match ($class) {
				AccessMember::class => $member,
				AccessProject::class => new AccessProject((int) $id),
				AccessWorkspace::class => new AccessWorkspace((int) $id),
			});
			return $repository;
		});
		$manager->expects($persist ? self::once() : self::never())->method('persist')->willReturnCallback(function ($object) use ($controller) {
			self::assertSame(1, $controller->submissions);
			self::assertTrue($object->activated, 'Authorized callbacks may perform their domain transition before persistence.');
		});
		$manager->expects($persist ? self::once() : self::never())->method('flush');
		$uow = $this->createStub(UnitOfWork::class);
		$uow->method('getEntityIdentifier')->willReturnCallback(fn($object) => $object->id === null ? [] : ['id' => $object->id]);
		$manager->method('getUnitOfWork')->willReturn($uow);
		$checker = $this->createStub(AuthorizationCheckerInterface::class);
		$checker->method('isGranted')->willReturnCallback(function (string $permission, SecuritySubject $subject) use ($controller): bool {
			$object = $subject->object;
			$controller->checked[] = $object;
			return match (true) {
				$object instanceof AccessWorkspace => $object->id === 1,
				$object instanceof AccessMember => ($object->project === null || $object->project->id === 1) && !$object->activated,
				default => false,
			};
		});
		$forms = Forms::createFormFactoryBuilder()->addExtension(new HttpFoundationExtension())
			->addExtension(new ValidatorExtension(Validation::createValidator()))->getFormFactory();
		$factory = $this->createStub(FormFactoryInterface::class);
		$factory->method('create')->willReturnCallback(function ($type, $data, array $options) use ($forms) {
			unset($options['csrf_protection']);
			$builder = $forms->createNamedBuilder('access', FormType::class, $data, [...$options,
				'data_class' => AccessMember::class,
				'constraints' => [new Callback(function (AccessMember $member, ExecutionContextInterface $context): void {
					if ($member->project !== null && $member->project->id !== 1) {
						$context->buildViolation('This project is not allowed.')->atPath('project')->addViolation();
					}
				})],
			]);
			$builder->add('project', TextType::class, ['constraints' => [new NotBlank()]]);
			$builder->get('project')->addModelTransformer(new CallbackTransformer(
				fn(?AccessProject $project) => $project === null ? '' : (string) $project->id,
				fn(?string $value) => $value === null || $value === '' ? null : new AccessProject((int) $value),
			));
			return $builder->getForm();
		});
		$services = (new ReflectionClass(CrudServiceContainer::class))->newInstanceWithoutConstructor();
		$services->entityManager = $manager;
		$services->authorizationChecker = $checker;
		$services->formFactory = $factory;
		$services->serializer = $this->createStub(CrudSerializer::class);
		$services->serializer->method('normalize')->willReturn([]);
		$services->templateProvider = null;
		$controller->setServiceContainer($services);
		$controller->setContext(new CrudContext($request));
		return $controller;
	}
}

#[Entity(AccessMember::class)]
#[EntityType(FormType::class)]
#[QueryParameterToFieldMap('workspace_id', 'project.workspace', false)]
#[QueryParameterToFieldMap('project_id', 'project', false)]
#[FormSubmitResolver('submitted')]
class AccessController extends AbstractCrudController
{
	public array $checked = [];
	public int $submissions = 0;

	public function getActions(Request $request, bool $onlyVisible = false, ?object $object = null): array
	{
		return array_map(fn($name) => (new Action($name, permission: 'edit'))->setMethod($name), ['list', 'add', 'edit']);
	}

	public function submitted(Request $request, Action $action, \Symfony\Component\Form\FormInterface $form): void
	{
		++$this->submissions;
		$form->getData()->activated = true;
	}
}

#[ORM\Entity]
class AccessMember
{
	#[ORM\Id]
	#[ORM\Column]
	public ?int $id = null;

	#[ORM\ManyToOne(targetEntity: AccessProject::class)]
	public ?AccessProject $project = null;

	public bool $activated = false;
}

#[ORM\Entity]
class AccessProject
{
	#[ORM\ManyToOne(targetEntity: AccessWorkspace::class)]
	public AccessWorkspace $workspace;

	public function __construct(#[ORM\Id] #[ORM\Column] public int $id)
	{
		$this->workspace = new AccessWorkspace($id);
	}
}

#[ORM\Entity]
class AccessWorkspace
{
	public function __construct(#[ORM\Id] #[ORM\Column] public int $id)
	{
	}
}
