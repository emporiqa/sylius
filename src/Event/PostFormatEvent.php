<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Event;

use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Dispatched after a product or page is formatted for webhook delivery: on
 * save, on retry, in the full sync and in emporiqa:test-connection.
 *
 * Listeners can modify the formatted data before it is queued or sent; with
 * an empty list nothing is sent for the item. The source entity (a product
 * or a page) is available for context.
 *
 * Not dispatched for stock-only changes (product.availability), nor when an
 * item is deleted.
 */
class PostFormatEvent extends Event
{
    public const NAME = 'emporiqa.post_format';

    public function __construct(
        private array $formattedEvents,
        private object $entity,
    ) {}

    /**
     * The events as the listeners leave them.
     *
     * @param array<array{type: string, data: array}> $formattedEvents
     *
     * @return array<array{type: string, data: array}>
     */
    public static function dispatch(?EventDispatcherInterface $dispatcher, array $formattedEvents, object $entity): array
    {
        // An empty list is an item that is not sent at all, for example a
        // product without a channel: a listener has nothing to change there.
        if ($dispatcher === null || $formattedEvents === []) {
            return $formattedEvents;
        }

        $event = new self($formattedEvents, $entity);
        $dispatcher->dispatch($event, self::NAME);

        return array_values($event->getFormattedEvents());
    }

    /** @return array<array{type: string, data: array}> */
    public function getFormattedEvents(): array
    {
        return $this->formattedEvents;
    }

    /** @param array<array{type: string, data: array}> $formattedEvents */
    public function setFormattedEvents(array $formattedEvents): void
    {
        $this->formattedEvents = $formattedEvents;
    }

    public function getEntity(): object
    {
        return $this->entity;
    }
}
