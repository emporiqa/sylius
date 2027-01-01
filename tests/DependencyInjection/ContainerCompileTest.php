<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Tests\DependencyInjection;

use Emporiqa\SyliusPlugin\Command\SyncPagesCommand;
use Emporiqa\SyliusPlugin\Command\SyncProductsCommand;
use Emporiqa\SyliusPlugin\Command\TestConnectionCommand;
use Emporiqa\SyliusPlugin\Controller\CartController;
use Emporiqa\SyliusPlugin\DependencyInjection\EmporiqaExtension;
use Emporiqa\SyliusPlugin\EventListener\PageDoctrineListener;
use Emporiqa\SyliusPlugin\EventSubscriber\ProductEventSubscriber;
use Emporiqa\SyliusPlugin\Service\CurrentStateBuilder;
use Emporiqa\SyliusPlugin\Service\CustomerPrices;
use Emporiqa\SyliusPlugin\Service\GuestContext;
use Emporiqa\SyliusPlugin\Service\PageFormatterInterface;
use Emporiqa\SyliusPlugin\Service\ProductFormatter;
use Emporiqa\SyliusPlugin\Service\WebhookEventQueue;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Inventory\Checker\AvailabilityCheckerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Routing\RequestContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The plugin's services compile into a container as a shop has them.
 * Everything outside the plugin (Sylius, Doctrine, Symfony) is a synthetic
 * stub, so a plugin service that needs one of the plugin's own services the
 * extension removed fails here as it fails in the shop.
 */
class ContainerCompileTest extends TestCase
{
    private const OWN_NAMESPACE = 'Emporiqa\\SyliusPlugin\\';

    private const BASE_CONFIG = [
        'store_id' => 'test-store',
        'webhook_url' => 'https://emporiqa.com/webhooks/sync/',
        'webhook_secret' => 'test-secret',
    ];

    public function testItCompilesWithTheDefaultConfiguration(): void
    {
        $container = $this->compile([]);

        $this->assertFalse($container->has(PageFormatterInterface::class));
        $this->assertSame([], $container->get(CurrentStateBuilder::class)->build(['page-1']));
    }

    public function testItCompilesWithPageClasses(): void
    {
        $container = $this->compile(['page_entity_classes' => ['App\\Entity\\Page']]);

        $this->assertTrue($container->has(PageFormatterInterface::class));
    }

    public function testItCompilesWithTheCartDisabled(): void
    {
        $container = $this->compile(['cart' => ['enabled' => false]]);

        $this->assertInstanceOf(CurrentStateBuilder::class, $container->get(CurrentStateBuilder::class));
    }

    /** Every service that sends products, pages or prices gets the shop's dispatcher, or its events never fire there. */
    public function testTheEventDispatcherReachesEveryServiceThatSendsProductsOrPages(): void
    {
        $container = $this->compile(['page_entity_classes' => ['App\\Entity\\Page']]);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        foreach ([
            ProductEventSubscriber::class,
            PageDoctrineListener::class,
            CurrentStateBuilder::class,
            SyncProductsCommand::class,
            SyncPagesCommand::class,
            TestConnectionCommand::class,
            CustomerPrices::class,
        ] as $service) {
            $this->assertSame($dispatcher, (new \ReflectionProperty($service, 'eventDispatcher'))->getValue($container->get($service)), $service);
        }
    }

    /** Without the shop's token storage nothing is built as a guest. */
    public function testWhatBuildsPayloadsInARequestGetsTheTokenStorage(): void
    {
        $container = new ContainerBuilder();
        (new EmporiqaExtension())->load([self::BASE_CONFIG], $container);
        $this->assertSame('security.token_storage', (string) $container->getDefinition(GuestContext::class)->getArgument('$tokenStorage'));

        $container = $this->compile(['page_entity_classes' => ['App\\Entity\\Page']]);
        foreach ([WebhookEventQueue::class, PageDoctrineListener::class] as $service) {
            $this->assertSame($container->get(GuestContext::class), (new \ReflectionProperty($service, 'guest'))->getValue($container->get($service)), $service);
        }
    }

    /** The formatter's address comes from default_uri and is not the router's own context, which each request changes. */
    public function testTheProductFormatterGetsTheConfiguredAddress(): void
    {
        $container = $this->compile([]);
        $context = (new \ReflectionProperty(ProductFormatter::class, 'defaultContext'))->getValue($container->get(ProductFormatter::class));

        $this->assertSame('shop.example.com', $context->getHost());
        $this->assertNotSame($container->get('router.request_context'), $context);
    }

    /** `sylius.checker.inventory.availability` exists only from Sylius 1.14; with it a shop on 1.12 or 1.13 does not start. */
    public function testTheStockCheckerIsNamedAsEverySyliusVersionNamesIt(): void
    {
        $container = new ContainerBuilder();
        (new EmporiqaExtension())->load([self::BASE_CONFIG], $container);

        $this->assertSame(
            AvailabilityCheckerInterface::class,
            (string) $container->getDefinition(CartController::class)->getArgument('$availabilityChecker'),
        );
    }

    private function compile(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('sylius.order_item_quantity_modifier.limit', 9999);
        $container->register('router.request_context', RequestContext::class)->setFactory([RequestContext::class, 'fromUri'])->setArguments(['https://shop.example.com'])->setPublic(true);
        (new EmporiqaExtension())->load([self::BASE_CONFIG + $config], $container);

        $stubs = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            if (str_starts_with($id, self::OWN_NAMESPACE)) {
                $definition->setPublic(true);
                $this->collectStubs($definition->getClass() ?? $id, $definition, $stubs);
            }
        }
        foreach ($container->getAliases() as $id => $alias) {
            if (str_starts_with($id, self::OWN_NAMESPACE)) {
                $alias->setPublic(true);
            }
        }
        foreach ($stubs as $id => $type) {
            if (!$container->has($id)) {
                $container->setDefinition($id, (new Definition($type))->setSynthetic(true)->setPublic(true));
            }
        }

        $container->compile();

        foreach ($stubs as $id => $type) {
            if ($type !== null) {
                $container->set($id, $this->createStub($type));
            }
        }

        return $container;
    }

    /**
     * The services from outside the plugin a plugin service's constructor
     * needs, explicitly wired or autowired, keyed by id with their type.
     *
     * @param array<string, ?string> $stubs
     */
    private function collectStubs(string $class, Definition $definition, array &$stubs): void
    {
        if (!class_exists($class)) {
            return;
        }
        $arguments = $definition->getArguments();
        foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $i => $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
            $argument = $arguments['$' . $parameter->getName()] ?? $arguments[$i] ?? null;
            if ($argument instanceof Reference) {
                if ($argument->getInvalidBehavior() === ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE
                    && !str_starts_with((string) $argument, self::OWN_NAMESPACE)
                    && !str_starts_with((string) $argument, 'emporiqa.')) {
                    $stubs[(string) $argument] = $typeName;
                }
            } elseif ($argument === null && $definition->isAutowired() && $typeName !== null
                && !str_starts_with($typeName, self::OWN_NAMESPACE)) {
                $stubs[$typeName] = $typeName;
            }
        }
    }
}
