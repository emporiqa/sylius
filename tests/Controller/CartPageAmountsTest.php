<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Emporiqa\SyliusPlugin\Controller\CartController;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Adjustment;
use Sylius\Component\Core\Model\AdjustmentInterface;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderItem;
use Sylius\Component\Core\Model\OrderItemUnit;
use Sylius\Component\Core\Model\Product;
use Sylius\Component\Core\Model\ProductTranslation;
use Sylius\Component\Core\Model\ProductVariant;
use Sylius\Component\Core\Repository\ProductVariantRepositoryInterface;
use Sylius\Component\Currency\Context\CurrencyContextInterface;
use Sylius\Component\Currency\Context\CurrencyNotFoundException;
use Sylius\Component\Currency\Converter\CurrencyConverter;
use Sylius\Component\Currency\Model\Currency;
use Sylius\Component\Currency\Model\ExchangeRate;
use Sylius\Component\Currency\Repository\ExchangeRateRepositoryInterface;
use Sylius\Component\Order\Context\CartContextInterface;
use Sylius\Component\Order\Factory\OrderItemUnitFactoryInterface;
use Sylius\Component\Order\Modifier\OrderItemQuantityModifier;
use Sylius\Component\Order\Modifier\OrderModifier;
use Sylius\Component\Order\Processor\OrderProcessorInterface;
use Sylius\Component\Product\Model\ProductOption;
use Sylius\Component\Product\Model\ProductOptionValue;
use Sylius\Component\Product\Model\ProductOptionValueTranslation;
use Sylius\Component\Product\Model\ProductVariantTranslation;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * The chat's cart shows what Sylius's cart page shows: converted amounts, the
 * price per piece after a unit promotion, the total after a quantity change,
 * and which variant each line is. With Sylius's own cart, item, quantity
 * modifier and currency converter.
 */
class CartPageAmountsTest extends TestCase
{
    /** @var array<int, ProductVariant> */
    private array $variants = [];

    public function testOneCurrencyAndNoPromotionAnswersAsBefore(): void
    {
        $order = $this->cart();
        $this->line($order, 7, 'Mug', 1250, 2);

        $this->assertSame(
            '{"product_id":"product-70","variation_id":"variation-7","name":"Mug","quantity":2,"unit_price":12.5,"image_url":null,"product_url":null}',
            json_encode($this->cartData($order)['items'][0]),
        );
        $this->assertSame([25.0, 'USD'], $this->totals($order));
    }

    public function testAmountsAreInTheCurrencyTheShopperChose(): void
    {
        $order = $this->cart();
        $this->line($order, 7, 'Mug', 10000, 1);
        $controller = $this->controller($order, 'EUR', 0.92);

        $data = $this->cartData($order, $controller);
        $this->assertSame([92.0, 92.0, 'EUR'], [$data['items'][0]['unit_price'], $data['total'], $data['currency']]);
    }

    /** A shop with its own cart context may keep the cart in the shopper's currency. */
    public function testACartKeptInTheShoppersCurrencyIsNotConvertedAgain(): void
    {
        $order = $this->cart();
        $order->setCurrencyCode('EUR');
        $this->line($order, 7, 'Mug', 9200, 1);

        $this->assertSame([92.0, 'EUR'], $this->totals($order, $this->controller($order, 'EUR', 0.92)));
    }

    /** The cart page formats the unconverted amount in the chosen currency. */
    public function testWithoutAnExchangeRateTheAmountsStayAsOnTheCartPage(): void
    {
        $order = $this->cart();
        $this->line($order, 7, 'Mug', 10000, 1);

        $this->assertSame([100.0, 'EUR'], $this->totals($order, $this->controller($order, 'EUR', null)));
    }

    public function testNoCurrencyFoundFallsBackToTheChannelsOwn(): void
    {
        $order = $this->cart();
        $this->line($order, 7, 'Mug', 10000, 1);

        $this->assertSame([100.0, 'USD'], $this->totals($order, $this->controller($order, null, 0.92)));
    }

    public function testThePricePerPieceIsAfterAUnitPromotion(): void
    {
        $order = $this->cart();
        $item = $this->line($order, 7, 'Mug', 10000, 2);
        foreach ($item->getUnits() as $unit) {
            $unit->addAdjustment($this->adjustment(AdjustmentInterface::ORDER_UNIT_PROMOTION_ADJUSTMENT, -1000));
        }

        $data = $this->cartData($order);
        $this->assertSame([90.0, 180.0], [$data['items'][0]['unit_price'], $data['total']]);
    }

    public function testTheTotalIsCalculatedAgainAfterAQuantityChange(): void
    {
        $order = $this->cart();
        $this->line($order, 7, 'Mug', 10000, 3);
        $controller = $this->controller($order);

        $data = $this->post($controller, 'update', ['variation_id' => 'variation-7', 'quantity' => 5]);
        $this->assertSame([5, 450.0], [$data['item_count'], (float) $data['total']]);

        $data = $this->post($controller, 'add', ['items' => [['variation_id' => 'variation-7', 'quantity' => 1]]]);
        $this->assertSame([6, 540.0], [$data['item_count'], (float) $data['total']]);
    }

    public function testLinesOfOneProductAreToldApart(): void
    {
        $order = $this->cart();
        $option = new ProductOption();
        $option->setCode('size');
        $shirt = $this->product(1, 'T-shirt');
        $shirt->addOption($option);
        foreach ([11 => ['Small', 'Klein'], 12 => ['Large', 'Groß']] as $id => [$english, $german]) {
            $value = new ProductOptionValue();
            $value->setCurrentLocale('en_US');
            $value->setFallbackLocale('en_US');
            foreach (['en_US' => $english, 'de_DE' => $german] as $locale => $text) {
                $translation = new ProductOptionValueTranslation();
                $translation->setLocale($locale);
                $translation->setValue($text);
                $value->addTranslation($translation);
            }
            $this->line($order, $id, 'T-shirt', 1000, 1, $shirt)->getVariant()->addOptionValue($value);
        }
        $perfume = $this->product(2, 'Perfume');
        $this->line($order, 21, 'Perfume', 3000, 1, $perfume, '30 ml');
        $this->line($order, 22, 'Perfume', 5000, 1, $perfume, '50 ml');
        $this->line($order, 31, 'Mug', 500, 1, null, 'Mug variant');

        $this->assertSame(
            ['T-shirt - Klein', 'T-shirt - Groß', 'Perfume - 30 ml', 'Perfume - 50 ml', 'Mug'],
            array_column($this->cartData($order, locale: 'de_DE')['items'], 'name'),
        );
    }

    private function cart(): Order
    {
        $channel = new Channel();
        $channel->setCode('web');
        $channel->setBaseCurrency($this->currency('USD'));
        $order = new Order();
        $order->setChannel($channel);
        $order->setCurrencyCode('USD');

        return $order;
    }

    private function product(int $id, string $name): Product
    {
        $translation = new ProductTranslation();
        $translation->setLocale('en_US');
        $translation->setName($name);
        $product = new Product();
        (new \ReflectionProperty($product, 'id'))->setValue($product, $id);
        $product->setCurrentLocale('en_US');
        $product->setFallbackLocale('en_US');
        $product->addTranslation($translation);

        return $product;
    }

    private function line(Order $order, int $variantId, string $name, int $price, int $quantity, ?Product $product = null, ?string $variantName = null): OrderItem
    {
        $product ??= $this->product($variantId * 10, $name);
        $product->addChannel($order->getChannel());
        $variant = new ProductVariant();
        (new \ReflectionProperty($variant, 'id'))->setValue($variant, $variantId);
        $variant->setCurrentLocale('en_US');
        $variant->setFallbackLocale('en_US');
        $translation = new ProductVariantTranslation();
        $translation->setLocale('en_US');
        $translation->setName($variantName);
        $variant->addTranslation($translation);
        $product->addVariant($variant);
        $this->variants[$variantId] = $variant;

        $item = new OrderItem();
        $item->setVariant($variant);
        $item->setProductName($name);
        $item->setUnitPrice($price);
        for ($i = 0; $i < $quantity; ++$i) {
            new OrderItemUnit($item);
        }
        $order->addItem($item);

        return $item;
    }

    private function adjustment(string $type, int $amount): Adjustment
    {
        $adjustment = new Adjustment();
        $adjustment->setType($type);
        $adjustment->setAmount($amount);

        return $adjustment;
    }

    private function currency(string $code): Currency
    {
        $currency = new Currency();
        $currency->setCode($code);

        return $currency;
    }

    private function controller(Order $order, ?string $shopperCurrency = 'USD', ?float $rate = null): CartController
    {
        $carts = $this->createStub(CartContextInterface::class);
        $carts->method('getCart')->willReturn($order);
        $units = $this->createStub(OrderItemUnitFactoryInterface::class);
        $units->method('createForItem')->willReturnCallback(fn (OrderItem $item): OrderItemUnit => new OrderItemUnit($item));
        $modifier = new OrderItemQuantityModifier($units);
        $tenPercentOff = $this->createStub(OrderProcessorInterface::class);
        $tenPercentOff->method('process')->willReturnCallback(function (Order $order): void {
            $order->removeAdjustments(AdjustmentInterface::ORDER_PROMOTION_ADJUSTMENT);
            $order->addAdjustment($this->adjustment(AdjustmentInterface::ORDER_PROMOTION_ADJUSTMENT, -intdiv($order->getItemsTotal(), 10)));
        });
        $variants = $this->createStub(ProductVariantRepositoryInterface::class);
        $variants->method('find')->willReturnCallback(fn (int $id): ?ProductVariant => $this->variants[$id] ?? null);
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);

        $currencies = $this->createStub(CurrencyContextInterface::class);
        if ($shopperCurrency === null) {
            $currencies->method('getCurrencyCode')->willThrowException(new CurrencyNotFoundException());
        } else {
            $currencies->method('getCurrencyCode')->willReturn($shopperCurrency);
        }
        $rates = $this->createStub(ExchangeRateRepositoryInterface::class);
        if ($rate !== null) {
            $exchangeRate = new ExchangeRate();
            $exchangeRate->setSourceCurrency($this->currency('USD'));
            $exchangeRate->setTargetCurrency($this->currency('EUR'));
            $exchangeRate->setRatio($rate);
            $rates->method('findOneWithCurrencyPair')->willReturn($exchangeRate);
        }

        return new CartController(
            $carts,
            new OrderModifier($tenPercentOff, $modifier),
            $modifier,
            $this->createStub(FactoryInterface::class),
            $variants,
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(RouterInterface::class),
            csrfTokenManager: $csrf,
            orderProcessor: $tenPercentOff,
            currencyContext: $currencies,
            currencyConverter: new CurrencyConverter($rates),
        );
    }

    private function cartData(Order $order, ?CartController $controller = null, string $locale = 'en_US'): array
    {
        $request = new Request();
        $request->headers->set('X-Locale', $locale);
        $response = ($controller ?? $this->controller($order))->getCart($request);

        $cart = json_decode((string) $response->getContent(), true)['cart'];
        $cart['total'] = (float) $cart['total'];
        foreach ($cart['items'] as &$item) {
            $item['unit_price'] = (float) $item['unit_price'];
        }

        return $cart;
    }

    private function totals(Order $order, ?CartController $controller = null): array
    {
        $cart = $this->cartData($order, $controller);

        return [$cart['total'], $cart['currency']];
    }

    private function post(CartController $controller, string $action, array $body): array
    {
        $response = $controller->{$action}(new Request(content: json_encode($body)));

        return json_decode((string) $response->getContent(), true)['cart'];
    }
}
