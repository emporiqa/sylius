<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Service;

use Doctrine\ORM\QueryBuilder;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;

/**
 * The `orders_by_email` action: the newest orders placed with one email
 * address, so a store's team sees a customer's orders next to their email
 * in Emporiqa. Read-only; the email comes inside Emporiqa's signed request.
 *
 * Exactly the orders Order status opens with this email: the email of the
 * order's customer equal to it, case aside, never a partial match. Sylius
 * keeps one customer record per email, guests included, so guest and
 * account orders alike. Placed orders only (never a cart), in the channels
 * this plugin syncs, as customer_info lists them. Each order is answered as
 * customer_info answers it: never a name, address, customer id or the email.
 */
class OrdersByEmail
{
    public const MAX_ORDERS = 10;

    /** Emporiqa asks for two years; older orders are never answered, whatever date it sends. */
    public const MAX_LOOKBACK = '-2 years';

    /**
     * Rows read for at most MAX_ORDERS answers, so an order dropped by the
     * checks below (an order number Order status would not open) does not
     * push a real one out of the answer.
     */
    private const CANDIDATES = 20;

    private const MAX_EMAIL_LENGTH = 254;

    public function __construct(
        private OrderRepositoryInterface $orders,
        private ChannelMappingResolver $channels,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * The request's email, trimmed, '' when absent or not a string.
     */
    public static function email(array $payload): string
    {
        $value = $payload['email'] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @param array $payload decoded, signature-verified request body
     * @param int|null $now Unix time, for tests
     *
     * @return array response envelope
     */
    public function handle(array $payload, ?int $now = null): array
    {
        $rawEmail = $payload['email'] ?? null;
        $rawDate = $payload['placed_after'] ?? null;
        if (self::isBlank($rawEmail) || self::isBlank($rawDate)) {
            return ['status' => 'rejected', 'message_code' => 'missing_field'];
        }
        $email = self::email($payload);
        $placedAfter = is_string($rawDate) ? self::date($rawDate) : null;
        $limit = self::limit($payload['limit'] ?? null);
        if (!is_string($rawEmail)
            || strlen($email) > self::MAX_EMAIL_LENGTH
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $placedAfter === null
            || $limit === null
        ) {
            return ['status' => 'rejected', 'message_code' => 'invalid_field'];
        }

        $today = (new \DateTimeImmutable('@' . ($now ?? time())))->setTime(0, 0);
        if ($placedAfter > $today) {
            return ['status' => 'not_found'];
        }
        $from = max($placedAfter, $today->modify(self::MAX_LOOKBACK));

        $channelCodes = $this->channels->getAllKeys();
        if ($channelCodes === []) {
            return ['status' => 'not_found'];
        }

        $orders = [];
        foreach ($this->loadCandidates(mb_strtolower($email), $channelCodes, $from) as $order) {
            if (count($orders) >= $limit) {
                break;
            }
            if (!$this->isListed($order, $email, $channelCodes, $from)) {
                continue;
            }
            try {
                $orders[] = CustomerInfo::orderSummary($order);
            } catch (\Throwable $e) {
                // Never the message: it can quote the customer's data.
                $this->logger?->warning('Emporiqa orders_by_email left out an order', [
                    'exception_class' => $e::class,
                    'exception_code' => $e->getCode(),
                    'exception_file' => $e->getFile(),
                    'exception_line' => $e->getLine(),
                ]);
            }
        }

        if ($orders === []) {
            return ['status' => 'not_found'];
        }

        return ['status' => 'found', 'data' => ['orders' => $orders]];
    }

    /**
     * The query already asks for exactly these orders; every condition is
     * checked again here, with Order status' own email comparison, so a
     * decorated repository or a collation that calls more emails equal can
     * never hand over a cart or another customer's order.
     *
     * @param list<string> $channelCodes
     *
     * @phpstan-assert-if-true OrderInterface $order
     */
    private function isListed(mixed $order, string $email, array $channelCodes, \DateTimeImmutable $from): bool
    {
        if (!$order instanceof OrderInterface) {
            return false;
        }
        $placedAt = $order->getCheckoutCompletedAt();

        return $placedAt !== null
            && $placedAt >= $from
            && $order->getState() !== OrderInterface::STATE_CART
            && OrderStatusLookup::emailMatches($order, $email)
            && OrderStatusLookup::isValidOrderNumber((string) $order->getNumber())
            && in_array($order->getChannel()?->getCode(), $channelCodes, true);
    }

    /**
     * Placed orders whose customer has this canonical email, newest first.
     * An equality on the customer's unique email_canonical index, then that
     * customer's orders through the order's customer_id index; `%` and `_`
     * in an address are plain characters, never a pattern.
     *
     * @param string $canonicalEmail lower-cased, as Sylius canonicalizes it
     * @param list<string> $channelCodes
     *
     * @return iterable<mixed>
     */
    protected function loadCandidates(string $canonicalEmail, array $channelCodes, \DateTimeImmutable $from): iterable
    {
        return $this->candidateQuery($canonicalEmail, $channelCodes, $from)->getQuery()->getResult();
    }

    /**
     * @param list<string> $channelCodes
     */
    public function candidateQuery(string $canonicalEmail, array $channelCodes, \DateTimeImmutable $from): QueryBuilder
    {
        // Doctrine writes a datetime parameter in its own zone, as Sylius
        // stores checkoutCompletedAt: in the PHP default zone.
        $from = $from->setTimezone(new \DateTimeZone(date_default_timezone_get()));

        // Sylius' list query: carts excluded, the customer joined as "customer".
        return $this->orders->createListQueryBuilder()
            ->addSelect('emporiqa_channel')
            ->innerJoin('o.channel', 'emporiqa_channel')
            ->andWhere('customer.emailCanonical = :emporiqaEmail')
            ->andWhere('o.checkoutCompletedAt IS NOT NULL')
            ->andWhere('o.checkoutCompletedAt >= :emporiqaFrom')
            ->andWhere('emporiqa_channel.code IN (:emporiqaChannels)')
            ->setParameter('emporiqaEmail', $canonicalEmail)
            ->setParameter('emporiqaFrom', $from)
            ->setParameter('emporiqaChannels', $channelCodes)
            ->orderBy('o.checkoutCompletedAt', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->setMaxResults(self::CANDIDATES);
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * A calendar date (YYYY-MM-DD) as its first second in UTC; null when it is not one.
     */
    private static function date(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * 1 to MAX_ORDERS, MAX_ORDERS when absent; null when not a whole number.
     */
    private static function limit(mixed $value): ?int
    {
        if ($value === null) {
            return self::MAX_ORDERS;
        }
        $limit = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($limit)) {
            return null;
        }

        return max(1, min(self::MAX_ORDERS, $limit));
    }
}
