<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Command;

use Emporiqa\SyliusPlugin\Service\WebhookEventQueue;
use Emporiqa\SyliusPlugin\Service\WebhookSenderInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

abstract class AbstractSyncCommand extends Command
{
    public function __construct(
        protected WebhookSenderInterface $webhookSender,
        protected ?LoggerInterface $logger = null,
        protected ?WebhookEventQueue $webhookQueue = null,
        protected string $webhookUrl = '',
    ) {
        parent::__construct();
    }

    /**
     * A page of the Emporiqa dashboard on the host the shop sends its
     * webhooks to, so a shop connected to another Emporiqa host is not sent
     * to emporiqa.com.
     */
    public static function platformUrl(string $webhookUrl, string $path): string
    {
        $parts = parse_url($webhookUrl);
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        if ($host === '') {
            return 'https://emporiqa.com/' . ltrim($path, '/');
        }
        $scheme = in_array($parts['scheme'] ?? '', ['http', 'https'], true) ? $parts['scheme'] : 'https';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $scheme . '://' . $host . $port . '/' . ltrim($path, '/');
    }

    abstract protected function getEntityLabel(): string;

    abstract protected function getEntityName(): string;

    abstract protected function fetchEntities(): iterable;

    abstract protected function getTotalCount(): int;

    abstract protected function formatEntity(object $entity): array;

    protected function configure(): void
    {
        $this
            ->addOption('batch-size', 'b', InputOption::VALUE_REQUIRED, 'Number of items per batch', 50)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do not actually send webhooks')
            ->addOption('no-session', null, InputOption::VALUE_NONE, 'Skip sync session (sync.start/sync.complete events)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $batchSize = (int) $input->getOption('batch-size');
        $dryRun = $input->getOption('dry-run');
        $noSession = $input->getOption('no-session');

        if ($batchSize < 1) {
            $io->error('Batch size must be at least 1');
            return Command::FAILURE;
        }

        $entityLabel = $this->getEntityLabel();
        $entityName = $this->getEntityName();

        $io->title(sprintf('Syncing %s to Emporiqa', $entityLabel));

        if ($dryRun) {
            $io->note('Dry run mode - no webhooks will be sent');
        }

        try {
            $totalCount = $this->getTotalCount();
        } catch (\Exception $e) {
            $io->error(sprintf('Failed to fetch %s: %s', strtolower($entityLabel), $e->getMessage()));
            return Command::FAILURE;
        }

        $io->info(sprintf('Found %d %s to sync', $totalCount, strtolower($entityLabel)));

        if ($totalCount === 0) {
            $io->warning(sprintf('No %s found to sync', strtolower($entityLabel)));
            return Command::SUCCESS;
        }

        $sessionId = null;
        if (!$noSession && !$dryRun) {
            $sessionId = $this->startSyncSession($entityName, $io);
            if (!$sessionId) {
                $io->warning(sprintf(
                    'Could not start a sync session (%s). Syncing without one: everything is sent, but items deleted from the shop stay in Emporiqa until a sync with a session completes. A session left open by an interrupted sync expires after 10 minutes.',
                    $this->webhookSender->getLastError() ?? 'no answer from Emporiqa',
                ));
            }
        }

        $progressBar = $io->createProgressBar($totalCount);
        $progressBar->start();

        $eventsBatch = [];
        $successCount = 0;
        $errorCount = 0;
        /** @var array<string, true> $uniqueErrors */
        $uniqueErrors = [];

        foreach ($this->fetchEntities() as $entity) {
            try {
                $events = $this->formatEntity($entity);
            } catch (\Throwable $e) {
                $entityId = method_exists($entity, 'getId') ? $entity->getId() : '?';
                $this->logger?->error('Failed to format entity for sync', [
                    'entity' => get_class($entity),
                    'id' => $entityId,
                    'error' => $e->getMessage(),
                ]);
                $errorCount++;
                $progressBar->advance();
                continue;
            }

            if ($sessionId) {
                // Per-entity events go into ProductEventData / PageEventData,
                // both of which expect `sync_session_id` (see
                // core/schemas/webhooks.py). Only the envelope events
                // sync.start / sync.complete use the bare `session_id` key.
                // Don't conflate them — the Django pydantic models are
                // separate schemas with deliberately different field names.
                foreach ($events as &$event) {
                    $event['data']['sync_session_id'] = $sessionId;
                }
                unset($event);
            }

            array_push($eventsBatch, ...$events);

            if (count($eventsBatch) >= $batchSize) {
                $this->dispatchBatch($eventsBatch, $dryRun, $io, $successCount, $errorCount, $uniqueErrors);
                $eventsBatch = [];
            }

            $progressBar->advance();
        }

        if (!empty($eventsBatch)) {
            $this->dispatchBatch($eventsBatch, $dryRun, $io, $successCount, $errorCount, $uniqueErrors);
        }

        $progressBar->finish();
        $io->newLine();

        if ($sessionId && !$dryRun) {
            // sync.complete marks items unseen in this session as deleted on
            // the Emporiqa side — never send it when batches failed, or the
            // items from the failed batches would be wiped from the remote
            // index. Same guard as the Drupal reference implementation.
            if ($errorCount > 0) {
                $io->warning('Sync session was not finalized because errors occurred: items missing from this sync were NOT removed from Emporiqa. Re-run the sync after resolving the errors.');
            } elseif ($successCount > 0 && $this->completeSyncSession($sessionId, $entityName, $io)) {
                // Everything is sent and what is gone is removed, so changes
                // kept from a failed send earlier must not be sent over it.
                $this->webhookQueue?->forgetRetained($entityName === 'pages' ? 'page.' : 'product.');
            }
        }

        $io->text(sprintf('  %d events sent, %d errors', $successCount, $errorCount));

        if (!empty($uniqueErrors)) {
            $io->newLine();
            $io->section('Errors reported by Emporiqa');
            $io->listing(array_keys($uniqueErrors));
        }

        $io->newLine();
        if ($errorCount === 0) {
            $io->success(sprintf('%s sync completed successfully!', $entityLabel));
            $io->note(sprintf('Emporiqa will now process and enhance the synced data. This may take a few minutes depending on the volume. Check the results at: %s', self::platformUrl($this->webhookUrl, 'platform/' . $entityName . '/')));
            return Command::SUCCESS;
        }

        $io->warning(sprintf('%s sync completed with some errors', $entityLabel));
        $io->note('Successfully synced items will be processed and enhanced by Emporiqa. This may take a few minutes. You can check the results in the Products/Pages list in your Emporiqa dashboard.');
        return Command::FAILURE;
    }

    /**
     * Send a batch, update counters, and surface the friendly error to the
     * console + final summary on failure.
     *
     * @param array<array{type: string, data: array}> $eventsBatch
     * @param array<string, true>                     $uniqueErrors
     */
    private function dispatchBatch(
        array $eventsBatch,
        bool $dryRun,
        SymfonyStyle $io,
        int &$successCount,
        int &$errorCount,
        array &$uniqueErrors,
    ): void {
        if ($dryRun) {
            $successCount += count($eventsBatch);
            return;
        }

        try {
            if ($this->webhookSender->sendBatch($eventsBatch)) {
                $successCount += count($eventsBatch);
                return;
            }
            $message = $this->webhookSender->getLastError();
        } catch (\JsonException $e) {
            // Text that is not valid UTF-8, such as one a listener cut in the
            // middle of a character, costs this batch, not the whole sync.
            $message = sprintf('%s (not sent; the items are in the log)', $e->getMessage());
            $this->logger?->error('A sync batch cannot be encoded', [
                'items' => array_map(fn (array $event) => $event['data']['identification_number'] ?? '?', $eventsBatch),
                'error' => $e->getMessage(),
            ]);
        }

        $errorCount += count($eventsBatch);

        if ($message !== null && $message !== '') {
            $io->newLine();
            $io->warning(sprintf('Batch failed: %s', $message));
            $uniqueErrors[$message] = true;
        }
    }

    private function startSyncSession(string $entityName, SymfonyStyle $io): ?string
    {
        $sessionId = sprintf('%s-%s', $entityName, bin2hex(random_bytes(8)));

        $event = [
            'type' => 'sync.start',
            'data' => [
                'session_id' => $sessionId,
                'entity' => $entityName,
            ],
        ];

        if ($this->webhookSender->sendBatch([$event])) {
            $io->text(sprintf('  Started sync session: %s', $sessionId));
            return $sessionId;
        }

        return null;
    }

    private function completeSyncSession(string $sessionId, string $entityName, SymfonyStyle $io): bool
    {
        $event = [
            'type' => 'sync.complete',
            'data' => [
                'session_id' => $sessionId,
                'entity' => $entityName,
            ],
        ];

        if ($this->webhookSender->sendBatch([$event])) {
            $io->text(sprintf('  Completed sync session: %s', $sessionId));

            return true;
        }
        $io->warning(sprintf('  Failed to complete sync session: %s', $sessionId));

        return false;
    }
}
