<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Tests\Event;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Emporiqa\SyliusPlugin\Command\SyncAllCommand;
use Emporiqa\SyliusPlugin\Command\SyncPagesCommand;
use Emporiqa\SyliusPlugin\Command\SyncProductsCommand;
use Emporiqa\SyliusPlugin\Command\TestConnectionCommand;
use Emporiqa\SyliusPlugin\Event\PostFormatEvent;
use Emporiqa\SyliusPlugin\EventListener\PageDoctrineListener;
use Emporiqa\SyliusPlugin\EventSubscriber\ProductEventSubscriber;
use Emporiqa\SyliusPlugin\Model\PageInterface;
use Emporiqa\SyliusPlugin\Service\ChannelMappingResolver;
use Emporiqa\SyliusPlugin\Service\CurrentStateBuilder;
use Emporiqa\SyliusPlugin\Service\PageFormatter;
use Emporiqa\SyliusPlugin\Service\PageUrlResolverInterface;
use Emporiqa\SyliusPlugin\Service\ProductFormatter;
use Emporiqa\SyliusPlugin\Service\WebhookEventQueue;
use Emporiqa\SyliusPlugin\Service\WebhookSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Sylius\Bundle\CoreBundle\Doctrine\ORM\ProductRepository;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Product;
use Sylius\Component\Core\Model\ProductTranslation;
use Sylius\Component\Core\Model\ProductVariant;
use Sylius\Component\Core\Repository\ProductRepositoryInterface;
use Sylius\Component\Core\Repository\ProductVariantRepositoryInterface;
use Sylius\Component\Locale\Model\Locale;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\RouterInterface;

class FormatTestPage implements PageInterface
{
    /** @var Collection<int, object> */
    private Collection $translations;

    public function __construct(private int $id, string $title)
    {
        $this->translations = new ArrayCollection([new class($title) {
            public function __construct(private string $title) {}

            public function getLocale(): string
            {
                return 'en_US';
            }

            public function getTitle(): string
            {
                return $this->title;
            }

            public function getContent(): string
            {
                return '30 days';
            }
        }]);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getTranslations(): Collection
    {
        return $this->translations;
    }
}

/**
 * What a shop's PostFormatEvent listener changes is what Emporiqa receives,
 * wherever a product or page is sent from. Only the database, the router and
 * the HTTP transport are stubs; the assertions are on the HTTP bodies.
 */
class PostFormatEventTest extends TestCase
{
    private const PRODUCT_PLACES = ['product save', 'product retry', 'product full sync', 'test connection'];

    private const PAGE_PLACES = ['page save', 'page retry', 'page full sync'];

    /** @var list<Product> */
    private array $products;

    /** @var list<FormatTestPage> */
    private array $pages;

    private ?EventDispatcher $dispatcher;

    private WebhookSender $sender;

    /** @var list<array> every event in every HTTP request, in order */
    private array $received = [];

    /** @var list<string> */
    private array $logged = [];

    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->products = [$this->product(1, 'Mug')];
        $this->pages = [new FormatTestPage(1, 'Returns')];
        $this->dispatcher = new EventDispatcher();
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            array_push($this->received, ...json_decode($options['body'], true)['events']);

            return new MockResponse('{"status": "dry_run"}');
        });
        $this->sender = new WebhookSender($http, 'https://emporiqa.com/webhooks/sync/', 'store-1', 'secret');
        $this->logger = new class($this->logged) extends AbstractLogger {
            public function __construct(private array &$logged) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = $message . ': ' . ($context['error'] ?? '');
            }
        };
    }

    /** @return iterable<string, array{string}> */
    public static function places(): iterable
    {
        foreach ([...self::PRODUCT_PLACES, ...self::PAGE_PLACES] as $place) {
            yield $place => [$place];
        }
    }

    #[DataProvider('places')]
    public function testAListenersChangeIsSent(string $place): void
    {
        $this->rename();

        $events = $this->sentFrom($place);

        $this->assertCount(1, $events);
        $this->assertSame(
            in_array($place, self::PAGE_PLACES, true) ? 'Returns (changed)' : 'Mug (changed)',
            $this->titleOf($events[0]),
        );
    }

    #[DataProvider('places')]
    public function testAnEmptyListSendsNothingAndFailsNothing(string $place): void
    {
        $this->listen(fn (PostFormatEvent $event) => $event->setFormattedEvents([]));

        $this->assertSame([], $this->sentFrom($place));
        $this->assertSame([], $this->logged);
    }

    /** Same keys in the same order, with no listener and with no dispatcher at all. */
    #[DataProvider('places')]
    public function testWithoutAListenerTheFormattersOutputIsSentUnchanged(string $place): void
    {
        $formatted = in_array($place, self::PAGE_PLACES, true)
            ? $this->pageFormatter()->format($this->pages[0])
            : $this->productFormatter()->format($this->products[0]);
        $expected = json_encode(json_decode(json_encode($formatted), true));

        $this->assertSame($expected, json_encode($this->sentFrom($place)));

        $this->dispatcher = null;
        $this->assertSame($expected, json_encode($this->sentFrom($place)));
    }

    /** The weekly full sync used to put the original data back over what a save had sent. */
    public function testAFullSyncAfterASaveSendsTheSameData(): void
    {
        $this->rename();

        $saved = [...$this->sentFrom('product save'), ...$this->sentFrom('page save')];
        $this->received = [];
        $this->syncAll();
        $synced = $this->receivedItems();

        $this->assertSame('Mug (changed)', $this->titleOf($saved[0]));
        $this->assertSame($saved, $synced);
    }

    public function testADryRunGoesThroughTheListenerAndSendsNothing(): void
    {
        $seen = [];
        $this->listen(function (PostFormatEvent $event) use (&$seen): void {
            $seen[] = $event->getEntity();
        });

        $tester = $this->syncAll(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame([$this->products[0], $this->pages[0]], $seen);
        $this->assertSame([], $this->received);
    }

    public function testAnItemEmptiedInAFullSyncLeavesTheOthersAndTheSessionAlone(): void
    {
        $this->products[] = $this->product(2, 'Cup');
        $this->listen(function (PostFormatEvent $event): void {
            if ($event->getEntity() === $this->products[0]) {
                $event->setFormattedEvents([]);
            }
        });

        $tester = $this->syncProducts();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['sync.start', 'product.updated', 'sync.complete'], array_column($this->received, 'type'));
        $this->assertStringContainsString('1 events sent, 0 errors', $tester->getDisplay());
    }

    /**
     * A listener that writes to `$events[0]` without looking would turn the empty
     * list into an entry without a type, and Emporiqa refuses the whole batch.
     */
    public function testAnItemThatIsNotSentDoesNotReachTheListener(): void
    {
        $this->products[0]->removeChannel($this->products[0]->getChannels()->first());
        $this->products[] = $this->product(2, 'Cup');
        $this->rename();

        $this->syncProducts();

        $this->assertSame(['sync.start', 'product.updated', 'sync.complete'], array_map(fn (array $event) => $event['type'] ?? 'no type', $this->received));
        $this->assertSame('Cup (changed)', $this->titleOf($this->receivedItems()[0]));
    }

    /** With a gap in the keys, JSON would carry an object instead of a list. */
    public function testAListenerMayUnsetOneOfTheEvents(): void
    {
        $this->listen(function (PostFormatEvent $event): void {
            $events = $event->getFormattedEvents();
            unset($events[0]);
            $event->setFormattedEvents($events);
        });

        $this->assertSame([['type' => 'b']], PostFormatEvent::dispatch($this->dispatcher, [['type' => 'a'], ['type' => 'b']], $this->products[0]));
    }

    /** @return iterable<string, array{\Closure(PostFormatEvent): void}> */
    public static function badListeners(): iterable
    {
        yield 'throws' => [fn (PostFormatEvent $event) => throw new \LogicException('Listener bug')];
        yield 'cuts a text in the middle of a character' => [function (PostFormatEvent $event): void {
            $events = $event->getFormattedEvents();
            $events[0]['data']['names']['web']['en_US'] = substr('é', 0, 1);
            $event->setFormattedEvents($events);
        }];
    }

    /** The session stays open, so the item that failed is not removed from Emporiqa. */
    #[DataProvider('badListeners')]
    public function testOneProductAListenerBreaksDoesNotStopTheFullSync(\Closure $break): void
    {
        array_push($this->products, $this->product(2, 'Cup'), $this->product(3, 'Bowl'));
        $this->listen(function (PostFormatEvent $event) use ($break): void {
            if ($event->getEntity() === $this->products[1]) {
                $break($event);
            }
        });

        $tester = $this->syncProducts(['--batch-size' => 1]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame(['Mug', 'Bowl'], array_map($this->titleOf(...), $this->receivedItems()));
        $this->assertNotContains('sync.complete', array_column($this->received, 'type'));
        $this->assertStringContainsString('2 events sent, 1 errors', $tester->getDisplay());
        $this->assertCount(1, $this->logged);
    }

    public function testAListenerThatThrowsOnAPageDoesNotBreakSavingIt(): void
    {
        $this->listen(fn () => throw new \LogicException('Listener bug'));

        $this->assertSame([], $this->sentFrom('page save'));
        $this->assertSame(['Failed to queue page webhook: Listener bug'], $this->logged);
    }

    /** As for a new product: the listener sees the type that is sent. */
    public function testAListenerSeesANewPageAsCreated(): void
    {
        $seen = null;
        $this->listen(function (PostFormatEvent $event) use (&$seen): void {
            $seen = $event->getFormattedEvents()[0]['type'];
        });
        $em = $this->entityManager();
        $queue = new WebhookEventQueue($this->sender, $this->logger);
        $listener = $this->pageListener($queue);

        $listener->postPersist(new PostPersistEventArgs($this->pages[0], $em));
        $listener->postFlush(new PostFlushEventArgs($em));
        $queue->flush();

        $this->assertSame('page.created', $seen);
        $this->assertSame(['page.created'], array_column($this->received, 'type'));
    }

    public function testTestConnectionNamesTheListenerThatLeftNothingToSend(): void
    {
        $this->listen(fn (PostFormatEvent $event) => $event->setFormattedEvents([]));

        $tester = $this->testConnection();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Connection not tested: a PostFormatEvent listener', $tester->getDisplay());
        $this->assertStringNotContainsString('channels', $tester->getDisplay());
    }

    /** @return list<array> the product and page events that reached the HTTP client */
    private function sentFrom(string $place): array
    {
        $this->received = [];
        match ($place) {
            'product save' => $this->saveProduct(),
            'page save' => $this->savePage(),
            'product retry' => $this->sender->sendBatch($this->currentState(['product-1'])),
            'page retry' => $this->sender->sendBatch($this->currentState(['page-1'])),
            'product full sync' => $this->assertSame(Command::SUCCESS, $this->syncProducts()->getStatusCode()),
            'page full sync' => $this->assertSame(Command::SUCCESS, $this->syncPages()->getStatusCode()),
            'test connection' => $this->assertSame(Command::SUCCESS, $this->testConnection()->getStatusCode()),
        };

        return $this->receivedItems();
    }

    /** @return list<array> */
    private function receivedItems(): array
    {
        $items = [];
        foreach ($this->received as $event) {
            if (!str_starts_with($event['type'], 'sync.')) {
                unset($event['data']['sync_session_id']);
                $items[] = $event;
            }
        }

        return $items;
    }

    private function titleOf(array $event): string
    {
        return ($event['data']['names'] ?? $event['data']['titles'])['web']['en_US'];
    }

    private function listen(callable $listener): void
    {
        $this->dispatcher->addListener(PostFormatEvent::NAME, $listener);
    }

    private function rename(): void
    {
        $this->listen(function (PostFormatEvent $event): void {
            $field = $event->getEntity() instanceof PageInterface ? 'titles' : 'names';
            $events = $event->getFormattedEvents();
            $events[0]['data'][$field]['web']['en_US'] .= ' (changed)';
            $event->setFormattedEvents($events);
        });
    }

    private function saveProduct(): void
    {
        $queue = new WebhookEventQueue($this->sender, $this->logger);
        (new ProductEventSubscriber($queue, $this->productFormatter(), true, $this->logger, $this->dispatcher))
            ->onProductUpdate(new ResourceControllerEvent($this->products[0]));
        $queue->flush();
    }

    private function savePage(): void
    {
        $em = $this->entityManager();
        $queue = new WebhookEventQueue($this->sender, $this->logger);
        $listener = $this->pageListener($queue);
        $listener->postUpdate(new PostUpdateEventArgs($this->pages[0], $em));
        $listener->postFlush(new PostFlushEventArgs($em));
        $queue->flush();
    }

    private function pageListener(WebhookEventQueue $queue): PageDoctrineListener
    {
        return new PageDoctrineListener($queue, $this->pageFormatter(), [FormatTestPage::class], true, $this->logger, $this->dispatcher);
    }

    private function currentState(array $identificationNumbers): array
    {
        $failed = [];
        $events = (new CurrentStateBuilder(
            $this->productRepository(),
            $this->createStub(ProductVariantRepositoryInterface::class),
            $this->productFormatter(),
            $this->pageFormatter(),
            $this->entityManager(),
            [FormatTestPage::class],
            eventDispatcher: $this->dispatcher,
        ))->build($identificationNumbers, $failed);
        $this->assertSame([], $failed);

        return $events;
    }

    private function syncProductsCommand(): SyncProductsCommand
    {
        return new SyncProductsCommand($this->productRepository(), $this->productFormatter(), $this->entityManager(), $this->sender, $this->logger, eventDispatcher: $this->dispatcher);
    }

    private function syncPagesCommand(): SyncPagesCommand
    {
        return new SyncPagesCommand($this->entityManager(), $this->pageFormatter(), [FormatTestPage::class], $this->sender, $this->logger, eventDispatcher: $this->dispatcher);
    }

    private function syncProducts(array $input = []): CommandTester
    {
        return $this->execute($this->syncProductsCommand(), $input);
    }

    private function syncPages(): CommandTester
    {
        return $this->execute($this->syncPagesCommand());
    }

    private function syncAll(array $input = []): CommandTester
    {
        $all = new SyncAllCommand();
        $application = new Application();
        $application->addCommands([$this->syncProductsCommand(), $this->syncPagesCommand(), $all]);

        return $this->execute($all, $input);
    }

    private function testConnection(): CommandTester
    {
        return $this->execute(new TestConnectionCommand($this->sender, $this->productRepository(), $this->productFormatter(), eventDispatcher: $this->dispatcher));
    }

    private function execute(Command $command, array $input = []): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    private function product(int $id, string $name): Product
    {
        $channel = new Channel();
        $channel->setCode('web');
        $locale = new Locale();
        $locale->setCode('en_US');
        $channel->addLocale($locale);

        $translation = new ProductTranslation();
        $translation->setLocale('en_US');
        $translation->setName($name);
        $translation->setDescription('Holds 300 ml');
        $translation->setSlug(strtolower($name));

        $variant = new ProductVariant();
        $variant->setCode('V' . $id);

        $product = new Product();
        (new \ReflectionProperty($product, 'id'))->setValue($product, $id);
        $product->setCurrentLocale('en_US');
        $product->setFallbackLocale('en_US');
        $product->setCode('P' . $id);
        $product->addTranslation($translation);
        $product->addVariant($variant);
        $product->addChannel($channel);

        return $product;
    }

    private function productFormatter(): ProductFormatter
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturn('https://shop.example.com/product');

        return new ProductFormatter($router, new ChannelMappingResolver(), ['en_US']);
    }

    private function pageFormatter(): PageFormatter
    {
        $channel = new Channel();
        $channel->setCode('web');
        $channels = $this->createStub(ChannelRepositoryInterface::class);
        $channels->method('findAll')->willReturn([$channel]);
        $urls = $this->createStub(PageUrlResolverInterface::class);
        $urls->method('resolveUrl')->willReturn('https://shop.example.com/page');

        return new PageFormatter($urls, new ChannelMappingResolver($channels), ['en_US']);
    }

    private function productRepository(): ProductRepositoryInterface
    {
        $repository = $this->createStub(ProductRepository::class);
        $repository->method('find')->willReturn($this->products[0]);
        $repository->method('findBy')->willReturn($this->products);
        $repository->method('createQueryBuilder')->willReturnCallback(
            fn (): QueryBuilder => $this->entityManager($this->products)->createQueryBuilder()->select('p')->from(Product::class, 'p'),
        );

        return $repository;
    }

    /** @param list<object>|null $rows what its queries return, the pages by default */
    private function entityManager(?array $rows = null): EntityManagerInterface
    {
        $rows ??= $this->pages;
        $query = $this->createStub(Query::class);
        $query->method('setParameters')->willReturnSelf();
        $query->method('setFirstResult')->willReturnSelf();
        $query->method('setMaxResults')->willReturnSelf();
        $query->method('getSingleScalarResult')->willReturn(count($rows));
        $query->method('toIterable')->willReturn($rows);
        $query->method('getSingleColumnResult')->willReturn(array_keys($rows));
        $query->method('getResult')->willReturn($rows);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('createQuery')->willReturn($query);
        $em->method('createQueryBuilder')->willReturnCallback(fn (): QueryBuilder => new QueryBuilder($em));
        $em->method('getClassMetadata')->willReturn($this->createStub(ClassMetadata::class));
        $em->method('find')->willReturn($this->pages[0]);
        $em->method('contains')->willReturn(true);

        return $em;
    }
}
