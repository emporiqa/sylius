<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Event;

use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when the Customer prices action found the signed-in customer,
 * after `data` is filled and before it is signed and sent.
 *
 * `data` keys: `currency`, `prices_include_tax` and `products` (identification
 * number => its prices). A product without an entry falls back to the synced
 * price, so a shop that hides prices also takes them out of the sync with
 * PostFormatEvent.
 *
 *     public function onCustomerPrices(CustomerPricesEvent $event): void
 *     {
 *         if ($event->getCustomer()->getGroup()?->getCode() !== 'wholesale') {
 *             $event->hidePrices();
 *         }
 *     }
 */
class CustomerPricesEvent extends Event
{
    public const NAME = 'emporiqa.customer_prices';

    public function __construct(
        private array $data,
        private CustomerInterface $customer,
        private ChannelInterface $channel,
    ) {}

    public function getData(): array
    {
        return $this->data;
    }

    public function setData(array $data): void
    {
        $this->data = $data;
    }

    /** This customer gets no prices of their own. */
    public function hidePrices(): void
    {
        $this->data['products'] = [];
    }

    public function getCustomer(): CustomerInterface
    {
        return $this->customer;
    }

    public function getChannel(): ChannelInterface
    {
        return $this->channel;
    }
}
