<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Emporiqa\SyliusPlugin\Event\PostFormatEvent;
use Emporiqa\SyliusPlugin\Service\ProductFormatterInterface;
use Emporiqa\SyliusPlugin\Service\WebhookEventQueue;
use Emporiqa\SyliusPlugin\Service\WebhookSenderInterface;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Repository\ProductRepositoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsCommand(
    name: 'emporiqa:sync:products',
    description: 'Sync all products to Emporiqa',
)]
class SyncProductsCommand extends AbstractSyncCommand
{
    public function __construct(
        private ProductRepositoryInterface $productRepository,
        private ProductFormatterInterface $formatter,
        private EntityManagerInterface $entityManager,
        WebhookSenderInterface $webhookSender,
        ?LoggerInterface $logger = null,
        ?WebhookEventQueue $webhookQueue = null,
        string $webhookUrl = '',
        private ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        parent::__construct($webhookSender, $logger, $webhookQueue, $webhookUrl);
    }

    protected function getEntityLabel(): string
    {
        return 'Products';
    }

    protected function getEntityName(): string
    {
        return 'products';
    }

    /**
     * Enabled products only: a disabled one has no page in the shop, and the
     * session's end removes it from Emporiqa. Read 50 at a time, so a product
     * disabled during a long sync is not sent as it was at the start.
     */
    protected function fetchEntities(): iterable
    {
        $ids = $this->enabledProducts()->select('p.id')->getQuery()->getSingleColumnResult();

        foreach (array_chunk($ids, 50) as $chunk) {
            $query = $this->enabledProducts()->andWhere('p.id IN (:ids)')->setParameter('ids', $chunk)->getQuery();
            foreach ($query->getResult() as $product) {
                yield $product;
                $this->entityManager->detach($product);
            }
        }
    }

    protected function getTotalCount(): int
    {
        return (int) $this->enabledProducts()->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
    }

    private function enabledProducts(): QueryBuilder
    {
        return $this->productRepository
            ->createQueryBuilder('p')
            ->andWhere('p.enabled = :enabled')
            ->setParameter('enabled', true);
    }

    /** One in no channel is not sent: the session's end removes it, as it does a disabled one. */
    protected function formatEntity(object $entity): array
    {
        if ($entity->getChannels()->isEmpty()) {
            return [];
        }

        return PostFormatEvent::dispatch($this->eventDispatcher, $this->formatter->format($entity), $entity);
    }
}
