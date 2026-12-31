<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Tests\Command;

use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Emporiqa\SyliusPlugin\Command\SyncProductsCommand;
use Emporiqa\SyliusPlugin\Service\ProductFormatterInterface;
use Emporiqa\SyliusPlugin\Service\WebhookSenderInterface;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\CoreBundle\Doctrine\ORM\ProductRepository;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Product;
use Symfony\Component\Console\Tester\CommandTester;

class SyncProductsCommandTest extends TestCase
{
    /** A product switched off while a long sync runs was sent as it was at the start, after its own deletion. */
    public function testAProductDisabledDuringTheSyncIsNotSent(): void
    {
        $products = [];
        for ($id = 1; $id <= 60; ++$id) {
            $products[$id] = new Product();
            (new \ReflectionProperty(Product::class, 'id'))->setValue($products[$id], $id);
            $products[$id]->addChannel(new Channel());
        }

        $formatter = $this->createStub(ProductFormatterInterface::class);
        $formatter->method('format')->willReturnCallback(
            fn (Product $product): array => [['type' => 'product.updated', 'data' => ['identification_number' => 'product-' . $product->getId()]]],
        );
        $sent = [];
        $sender = $this->createStub(WebhookSenderInterface::class);
        $sender->method('sendBatch')->willReturnCallback(function (array $events) use (&$sent, $products): bool {
            $products[60]->setEnabled(false);
            array_push($sent, ...array_filter(array_map(fn (array $event) => $event['data']['identification_number'] ?? null, $events)));

            return true;
        });

        $tester = new CommandTester(new SyncProductsCommand($this->repository($products), $formatter, $this->createStub(EntityManagerInterface::class), $sender));
        $tester->execute(['--no-session' => true, '--batch-size' => 10]);

        $this->assertSame(array_map(fn (int $id): string => 'product-' . $id, range(1, 59)), $sent);
    }

    /** @param array<int, Product> $products */
    private function repository(array $products): ProductRepository
    {
        $repository = $this->createStub(ProductRepository::class);
        $repository->method('createQueryBuilder')->willReturnCallback(function () use ($products): QueryBuilder {
            $enabled = fn (): array => array_filter($products, fn (Product $product): bool => $product->isEnabled());
            $builder = $this->createStub(QueryBuilder::class);
            // Query is final in the Doctrine ORM of Sylius 1.12.
            $query = $this->createStub((new \ReflectionClass(Query::class))->isFinal() ? AbstractQuery::class : Query::class);
            foreach (['select', 'andWhere'] as $method) {
                $builder->method($method)->willReturnSelf();
            }
            $builder->method('setParameter')->willReturnCallback(function (string $name, mixed $value) use ($builder, $query, $enabled): QueryBuilder {
                if ($name === 'ids') {
                    $query->method('getResult')->willReturnCallback(fn (): array => array_values(array_intersect_key($enabled(), array_flip($value))));
                }

                return $builder;
            });
            $builder->method('getQuery')->willReturn($query);
            $query->method('getSingleColumnResult')->willReturnCallback(fn (): array => array_keys($enabled()));
            $query->method('getSingleScalarResult')->willReturn(count($products));
            // What MySQL hands over for one query over all products: the rows as they were at the start.
            $query->method('toIterable')->willReturn($enabled());

            return $builder;
        });

        return $repository;
    }
}
