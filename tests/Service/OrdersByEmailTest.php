<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Emporiqa\SyliusPlugin\Service\ChannelMappingResolver;
use Emporiqa\SyliusPlugin\Service\OrdersByEmail;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShopUser;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\OrderShippingStates;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;

/**
 * The repository query is replaced by a fixed list: what the service must
 * still refuse on its own (carts, another customer's orders, channels not
 * synced, orders outside the window) is in that list on purpose, as a
 * database collation or a decorated repository could hand them over.
 */
class FixedCandidatesOrdersByEmail extends OrdersByEmail
{
    /** @var list<mixed> */
    public array $loaded = [];

    /** @var list<array{0: string, 1: list<string>, 2: \DateTimeImmutable}> */
    public array $asked = [];

    protected function loadCandidates(string $canonicalEmail, array $channelCodes, \DateTimeImmutable $from): iterable
    {
        $this->asked[] = [$canonicalEmail, $channelCodes, $from];

        return $this->loaded;
    }
}

class OrdersByEmailTest extends TestCase
{
    /** 2026-12-11T12:00:00Z */
    private const NOW = 1796990400;

    private Channel $web;

    private Channel $b2b;

    protected function setUp(): void
    {
        $this->web = $this->channel('default');
        $this->b2b = $this->channel('B2B');
    }

    private function channel(string $code): Channel
    {
        $channel = new Channel();
        $channel->setCode($code);

        return $channel;
    }

    private function customer(int $id, string $email, bool $account = false): Customer
    {
        $customer = new Customer();
        (new \ReflectionProperty($customer, 'id'))->setValue($customer, $id);
        $customer->setEmail($email);
        $customer->setFirstName('Anna');
        $customer->setLastName('Berg');
        if ($account) {
            $user = new ShopUser();
            $user->setEnabled(true);
            $customer->setUser($user);
        }

        return $customer;
    }

    /**
     * As Sylius places it: a signed-in checkout through
     * setCustomerWithAuthorization(), a guest one through setCustomer().
     */
    private function order(Customer $customer, string $number, ?string $placedAt, ?Channel $channel = null, bool $guest = false, string $state = OrderInterface::STATE_NEW): Order
    {
        $order = new Order();
        if ($guest) {
            $order->setCustomer($customer);
        } else {
            $order->setCustomerWithAuthorization($customer);
        }
        $order->setNumber($number);
        $order->setChannel($channel ?? $this->web);
        $order->setCurrencyCode('EUR');
        $order->setState($state);
        $order->setPaymentState(OrderPaymentStates::STATE_PAID);
        $order->setShippingState(OrderShippingStates::STATE_READY);
        if ($placedAt !== null) {
            $order->setCheckoutCompletedAt(new \DateTimeImmutable($placedAt));
        }
        (new \ReflectionProperty($order, 'total'))->setValue($order, 4999);

        return $order;
    }

    /** @param list<string> $synced */
    private function service(array $synced = ['default', 'B2B'], ?AbstractLogger $logger = null): FixedCandidatesOrdersByEmail
    {
        $channels = $this->createMock(ChannelRepositoryInterface::class);
        $channels->method('findAll')->willReturn(array_map(fn (string $code) => $this->channel($code), $synced));

        return new FixedCandidatesOrdersByEmail(
            $this->createMock(OrderRepositoryInterface::class),
            new ChannelMappingResolver($channels),
            $logger,
        );
    }

    private static function payload(array $overrides = []): array
    {
        return array_merge([
            'rule' => 'orders_by_email',
            'request_id' => 'o-1',
            'email' => 'anna@example.com',
            'limit' => 10,
            'placed_after' => '2024-12-11',
        ], $overrides);
    }

    /** @return list<string> */
    private static function numbers(array $answer): array
    {
        return array_column($answer['data']['orders'] ?? [], 'order_number');
    }

    public function testGuestAndAccountOrdersAreListedNewestFirstInTheCustomerInfoShape(): void
    {
        // Sylius keeps one customer record per email: a guest checkout with
        // an account's email sits on that account's customer.
        $anna = $this->customer(77, 'Anna@Example.com', true);
        $service = $this->service();
        $service->loaded = [
            $this->order($anna, '000000031', '2026-10-02T08:30:00+00:00', $this->b2b),
            $this->order($anna, '000000020', '2026-09-01T10:00:00+00:00', null, true),
        ];

        $answer = $service->handle(self::payload(), self::NOW);

        $this->assertSame('found', $answer['status']);
        $this->assertSame([
            ['order_number' => '000000031', 'placed_at' => '2026-10-02T08:30:00+00:00', 'status_code' => 'processing', 'total' => 49.99, 'currency' => 'EUR'],
            ['order_number' => '000000020', 'placed_at' => '2026-09-01T10:00:00+00:00', 'status_code' => 'processing', 'total' => 49.99, 'currency' => 'EUR'],
        ], $answer['data']['orders']);
        $this->assertSame('anna@example.com', $service->asked[0][0]);
        $this->assertSame(['default', 'B2B'], $service->asked[0][1]);
        $this->assertSame('2024-12-11T00:00:00+00:00', $service->asked[0][2]->format('c'));
    }

    public function testAGuestOnlyAddressIsListed(): void
    {
        $guest = $this->customer(90, 'guest@example.com');
        $service = $this->service();
        $service->loaded = [$this->order($guest, '000000040', '2026-11-01T09:00:00+00:00', null, true)];

        $this->assertSame(['000000040'], self::numbers($service->handle(self::payload(['email' => 'guest@example.com']), self::NOW)));
    }

    public function testAnotherCustomersOrderIsNeverListed(): void
    {
        $service = $this->service();
        $service->loaded = [
            $this->order($this->customer(78, 'bob@example.com', true), '000000050', '2026-11-01T09:00:00+00:00'),
            $this->order($this->customer(79, 'anna@example.com.evil'), '000000051', '2026-11-01T09:00:00+00:00', null, true),
            $this->order($this->customer(77, 'anna@example.com'), '000000052', '2026-11-01T09:00:00+00:00'),
        ];

        $this->assertSame(['000000052'], self::numbers($service->handle(self::payload(), self::NOW)));
    }

    public function testCartsAreNeverListed(): void
    {
        $anna = $this->customer(77, 'anna@example.com');
        $service = $this->service();
        $service->loaded = [
            $this->order($anna, '000000060', null),
            $this->order($anna, '000000061', '2026-11-01T09:00:00+00:00', null, false, OrderInterface::STATE_CART),
        ];

        $this->assertSame(['status' => 'not_found'], $service->handle(self::payload(), self::NOW));
    }

    public function testOnlyTheSyncedChannelsAreListed(): void
    {
        $anna = $this->customer(77, 'anna@example.com');
        $service = $this->service(['default']);
        $service->loaded = [
            $this->order($anna, '000000070', '2026-11-02T09:00:00+00:00', $this->b2b),
            $this->order($anna, '000000071', '2026-11-01T09:00:00+00:00', $this->web),
        ];

        $this->assertSame(['000000071'], self::numbers($service->handle(self::payload(), self::NOW)));
        $this->assertSame(['default'], $service->asked[0][1]);
    }

    public function testWithoutAnyChannelNothingIsLookedUp(): void
    {
        $service = $this->service([]);

        $this->assertSame(['status' => 'not_found'], $service->handle(self::payload(), self::NOW));
        $this->assertSame([], $service->asked);
    }

    public function testThePercentSignIsACharacterNotAPattern(): void
    {
        // What a LIKE 'a%@x.com' would have matched; equality never does.
        $service = $this->service();
        $service->loaded = [$this->order($this->customer(80, 'ab@x.com'), '000000080', '2026-11-01T09:00:00+00:00', null, true)];

        $answer = $service->handle(self::payload(['email' => 'a%@x.com']), self::NOW);

        $this->assertSame(['status' => 'not_found'], $answer);
        $this->assertSame('a%@x.com', $service->asked[0][0]);
    }

    public function testTheQueryIsAnEqualityOnTheCanonicalEmailAndBounded(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->method('createListQueryBuilder')->willReturn(
            (new QueryBuilder($em))->select('o')->from(Order::class, 'o')
                ->addSelect('customer')->leftJoin('o.customer', 'customer')
                ->andWhere('o.state != :state')->setParameter('state', OrderInterface::STATE_CART),
        );
        $service = new OrdersByEmail($orders, new ChannelMappingResolver());

        $query = $service->candidateQuery('a%@x.com', ['default'], new \DateTimeImmutable('2024-12-11T00:00:00+00:00'));

        $dql = $query->getDQL();
        $this->assertStringContainsString('customer.emailCanonical = :emporiqaEmail', $dql);
        $this->assertStringNotContainsStringIgnoringCase('LIKE', $dql);
        $this->assertStringContainsString('o.state != :state', $dql);
        $this->assertStringContainsString('o.checkoutCompletedAt IS NOT NULL', $dql);
        $this->assertStringContainsString('o.checkoutCompletedAt >= :emporiqaFrom', $dql);
        $this->assertStringContainsString('ORDER BY o.checkoutCompletedAt DESC, o.id DESC', $dql);
        $this->assertSame('a%@x.com', $query->getParameter('emporiqaEmail')?->getValue());
        $this->assertSame(['default'], $query->getParameter('emporiqaChannels')?->getValue());
        $this->assertSame(20, $query->getMaxResults());
    }

    public function testLimitIsClampedToOneToTen(): void
    {
        $anna = $this->customer(77, 'anna@example.com');
        $service = $this->service();
        for ($i = 0; $i < 15; ++$i) {
            $service->loaded[] = $this->order($anna, sprintf('%09d', 100 - $i), sprintf('2026-11-%02dT09:00:00+00:00', 28 - $i));
        }

        $this->assertCount(10, self::numbers($service->handle(self::payload(['limit' => 50]), self::NOW)));
        $this->assertCount(10, self::numbers($service->handle(self::payload(['limit' => null]), self::NOW)));
        $this->assertCount(10, self::numbers($service->handle(array_diff_key(self::payload(), ['limit' => 1]), self::NOW)));
        $this->assertCount(1, self::numbers($service->handle(self::payload(['limit' => 0]), self::NOW)));
        $this->assertCount(1, self::numbers($service->handle(self::payload(['limit' => -3]), self::NOW)));
        $this->assertCount(3, self::numbers($service->handle(self::payload(['limit' => '3']), self::NOW)));
    }

    public function testALimitThatIsNotAWholeNumberIsRejected(): void
    {
        $service = $this->service();
        foreach (['ten', 2.5, true, []] as $limit) {
            $this->assertSame(
                ['status' => 'rejected', 'message_code' => 'invalid_field'],
                $service->handle(self::payload(['limit' => $limit]), self::NOW),
            );
        }
        $this->assertSame([], $service->asked);
    }

    public function testPlacedAfterIsNeverMoreThanTwoYearsBack(): void
    {
        $anna = $this->customer(77, 'anna@example.com');
        $service = $this->service();
        $service->loaded = [
            $this->order($anna, '000000090', '2025-01-01T09:00:00+00:00'),
            $this->order($anna, '000000091', '2024-12-10T23:59:59+00:00'),
        ];

        $answer = $service->handle(self::payload(['placed_after' => '2015-01-01']), self::NOW);

        $this->assertSame('2024-12-11T00:00:00+00:00', $service->asked[0][2]->format('c'));
        $this->assertSame(['000000090'], self::numbers($answer), 'an order before the window is dropped even if the query returned it');
    }

    public function testALaterPlacedAfterIsKept(): void
    {
        $anna = $this->customer(77, 'anna@example.com');
        $service = $this->service();
        $service->loaded = [
            $this->order($anna, '000000092', '2026-11-05T00:00:00+00:00'),
            $this->order($anna, '000000093', '2026-11-04T23:59:59+00:00'),
        ];

        $answer = $service->handle(self::payload(['placed_after' => '2026-11-05']), self::NOW);

        $this->assertSame('2026-11-05T00:00:00+00:00', $service->asked[0][2]->format('c'));
        $this->assertSame(['000000092'], self::numbers($answer));
    }

    public function testAFuturePlacedAfterIsNotFoundWithoutALookup(): void
    {
        $service = $this->service();

        $this->assertSame(['status' => 'not_found'], $service->handle(self::payload(['placed_after' => '2026-12-12']), self::NOW));
        $this->assertSame([], $service->asked);
        $this->assertSame('found', $this->todayIsInTheWindow());
    }

    private function todayIsInTheWindow(): string
    {
        $service = $this->service();
        $service->loaded = [$this->order($this->customer(77, 'anna@example.com'), '000000094', '2026-12-11T08:00:00+00:00')];

        return $service->handle(self::payload(['placed_after' => '2026-12-11']), self::NOW)['status'];
    }

    public function testMissingFieldsAreRejectedBeforeAnyLookup(): void
    {
        $service = $this->service();
        foreach ([['email' => null], ['email' => '  '], ['placed_after' => null], ['placed_after' => '']] as $override) {
            $this->assertSame(
                ['status' => 'rejected', 'message_code' => 'missing_field'],
                $service->handle(array_filter(self::payload($override), static fn ($v) => $v !== null), self::NOW),
            );
        }
        $this->assertSame([], $service->asked);
    }

    public function testMalformedFieldsAreRejectedBeforeAnyLookup(): void
    {
        $service = $this->service();
        $cases = [
            ['email' => 'not-an-email'],
            ['email' => ['anna@example.com']],
            ['email' => str_repeat('a', 250) . '@example.com'],
            ['placed_after' => '2024-02-30'],
            ['placed_after' => '11.12.2024'],
            ['placed_after' => '2024-12-11T00:00:00'],
            ['placed_after' => 20241211],
        ];
        foreach ($cases as $override) {
            $this->assertSame(
                ['status' => 'rejected', 'message_code' => 'invalid_field'],
                $service->handle(self::payload($override), self::NOW),
                json_encode($override),
            );
        }
        $this->assertSame([], $service->asked);
    }

    public function testAnOrderNumberOrderStatusWouldNotOpenIsLeftOut(): void
    {
        $anna = $this->customer(77, 'anna@example.com');
        $service = $this->service();
        $service->loaded = [
            $this->order($anna, 'bad number!', '2026-11-02T09:00:00+00:00'),
            $this->order($anna, '000000095', '2026-11-01T09:00:00+00:00'),
        ];

        $this->assertSame(['000000095'], self::numbers($service->handle(self::payload(), self::NOW)));
    }

    public function testAnOrderThatCannotBeReadIsLeftOutAndLoggedWithoutItsMessage(): void
    {
        $anna = $this->customer(77, 'anna@example.com');
        $broken = $this->createMock(OrderInterface::class);
        $broken->method('getCheckoutCompletedAt')->willReturn(new \DateTimeImmutable('2026-11-03T09:00:00+00:00'));
        $broken->method('getState')->willReturn(OrderInterface::STATE_NEW);
        $broken->method('getCustomer')->willReturn($anna);
        $broken->method('getNumber')->willReturn('000000096');
        $broken->method('getChannel')->willReturn($this->web);
        $broken->method('getCurrencyCode')->willThrowException(new \RuntimeException('SQLSTATE: email anna@example.com'));
        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = $message . ' ' . json_encode($context);
            }
        };
        $service = $this->service(['default', 'B2B'], $logger);
        $service->loaded = [$broken, $this->order($anna, '000000097', '2026-11-01T09:00:00+00:00')];

        $this->assertSame(['000000097'], self::numbers($service->handle(self::payload(), self::NOW)));
        $this->assertCount(1, $logger->records);
        $this->assertStringNotContainsString('anna@example.com', $logger->records[0]);
        $this->assertStringContainsString('RuntimeException', $logger->records[0]);
        $this->assertStringContainsString('exception_line', $logger->records[0]);
    }

    public function testTheEmailIsNeverInTheAnswer(): void
    {
        $anna = $this->customer(77, 'anna@example.com', true);
        $service = $this->service();
        $service->loaded = [$this->order($anna, '000000098', '2026-11-01T09:00:00+00:00')];

        $encoded = (string) json_encode($service->handle(self::payload(), self::NOW));

        $this->assertStringNotContainsString('anna@example.com', $encoded);
        $this->assertStringNotContainsString('Anna', $encoded);
        $this->assertStringNotContainsString('"77"', $encoded);
    }
}
