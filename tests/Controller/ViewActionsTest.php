<?php

namespace Dakataa\Crud\Tests\Controller;

use Dakataa\Crud\Attribute\Action;
use Dakataa\Crud\Attribute\Column;
use Dakataa\Crud\Attribute\Entity;
use Dakataa\Crud\Attribute\Enum\ActionVisibilityEnum;
use Dakataa\Crud\Attribute\Resolver\ActionAccessGrantedResolver;
use Dakataa\Crud\Attribute\Resolver\EntityResolver;
use Dakataa\Crud\Controller\AbstractCrudController;
use Dakataa\Crud\Controller\CrudServiceContainer;
use Dakataa\Crud\Serializer\CrudSerializer;
use Dakataa\Crud\Service\ActionCollection;
use Dakataa\Crud\Service\CrudContext;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class ViewActionsTest extends TestCase
{
	public function testViewSerializesOnlyVisibleObjectActionsGrantedForTheLoadedObject(): void
	{
		[$controller, $request] = $this->controller();
		$payload = json_decode($controller->view($request, 7)->getContent(), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['view', 'edit', 'delete'], array_column($payload['action'], 'name'));
		$edit = $payload['action'][1];
		self::assertSame('object', $edit['visibility']);
		self::assertSame('edit', $edit['permission']);
		self::assertSame('/items/{id}/edit', $edit['route']['path']);
		self::assertSame(['id'], $edit['route']['variables']);
		self::assertSame([$controller->object, $controller->object], $controller->resolvedObjects);
	}

	public function testObjectDecisionsAreNotCachedAcrossGetActionsCalls(): void
	{
		[$controller, $request] = $this->controller();
		$locked = new ViewActionEntity();
		$locked->locked = true;

		$names = fn(?object $object) => array_column($controller->getActions($request, true, $object), 'name');
		self::assertContains('edit', $names($controller->object));
		self::assertNotContains('edit', $names($locked));
		self::assertNotContains('delete', $names($locked));
		self::assertContains('edit', $names($controller->object));
		self::assertContains('edit', $names(null));
		self::assertNull(end($controller->resolvedObjects));
	}

	public function testPermissionDenialIsPreservedByTheResolver(): void
	{
		[$controller, $request] = $this->controller();
		$controller->denied = ['delete'];
		$payload = json_decode($controller->view($request, 7)->getContent(), true, flags: JSON_THROW_ON_ERROR);

		self::assertSame(['view', 'edit'], array_column($payload['action'], 'name'));
	}

	public function testEmptyActionsSerializeAsAnArray(): void
	{
		[$controller, $request] = $this->controller();
		$controller->object->locked = true;
		$controller->hideView = true;
		$payload = json_decode($controller->view($request, 7)->getContent(), true, flags: JSON_THROW_ON_ERROR);

		self::assertSame([], $payload['action']);
		self::assertStringContainsString('"action":[]', $controller->view($request, 7)->getContent());
	}

	private function controller(): array
	{
		$request = new Request(attributes: ['_controller' => ViewActionController::class.'::view']);
		$request->setRequestFormat('json');
		$routes = new RouteCollection();
		foreach (['view', 'edit', 'delete', 'add', 'internal', 'hidden'] as $name) {
			$routes->add(ViewActionController::class.'::'.$name, new Route('/items/{id}/'.$name));
		}
		$router = $this->createStub(RouterInterface::class);
		$router->method('getRouteCollection')->willReturn($routes);
		$metadata = new ClassMetadata(ViewActionEntity::class);
		$metadata->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);
		$metadata->initializeReflection(new RuntimeReflectionService());
		$metadata->wakeupReflection(new RuntimeReflectionService());
		$manager = $this->createStub(EntityManagerInterface::class);
		$manager->method('getClassMetadata')->willReturn($metadata);
		$services = (new ReflectionClass(CrudServiceContainer::class))->newInstanceWithoutConstructor();
		$services->entityManager = $manager;
		$services->actionCollection = new ActionCollection(new ServiceLocator([]), $router, $this->createStub(AuthorizationCheckerInterface::class));
		$services->serializer = new CrudSerializer($router);
		$services->templateProvider = null;
		$controller = new ViewActionController();
		$controller->setServiceContainer($services);
		$controller->setContext(new CrudContext($request));

		return [$controller, $request];
	}
}

class ViewActionEntity
{
	public int $id = 7;
	public bool $locked = false;

	public function getId(): int
	{
		return $this->id;
	}
}

#[Entity(ViewActionEntity::class, actions: ['view', 'edit', 'delete', 'add', 'internal', 'hidden'])]
#[Column('id', searchable: false)]
#[EntityResolver('findObject', actions: ['view'])]
#[ActionAccessGrantedResolver('resolveAccess', actions: ['edit', 'delete'])]
#[Action('view', visibility: ActionVisibilityEnum::Object, permission: 'view')]
#[Action('edit', visibility: ActionVisibilityEnum::Object, permission: 'edit')]
#[Action('delete', visibility: ActionVisibilityEnum::Object, permission: 'delete')]
class ViewActionController extends AbstractCrudController
{
	public ViewActionEntity $object;
	public array $resolvedObjects = [];
	public array $denied = [];
	public bool $hideView = false;

	public function __construct()
	{
		$this->object = new ViewActionEntity();
	}

	public function findObject(): ViewActionEntity
	{
		return $this->object;
	}

	public function isAccessGranted(string $permission, ?object $object = null): bool
	{
		return !in_array($permission, $this->denied, true);
	}

	public function isActionVisible(Request $request, Action $action): bool
	{
		return $action->name !== 'hidden' && (!$this->hideView || $action->name !== 'view');
	}

	public function resolveAccess(Request $request, Action $action, ?object $object, bool $granted): bool
	{
		$this->resolvedObjects[] = $object;
		return $granted && ($object === null || !$object->locked);
	}

	#[Action(visibility: ActionVisibilityEnum::Internal)]
	public function internal(): void
	{
	}

	#[Action(visibility: ActionVisibilityEnum::Object)]
	public function hidden(): void
	{
	}
}
