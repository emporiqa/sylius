<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Tests\Service;

use Doctrine\Common\Collections\ArrayCollection;
use Emporiqa\SyliusPlugin\Service\ChannelMappingResolver;
use Emporiqa\SyliusPlugin\Service\ProductFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Attribute\Model\AttributeInterface;
use Sylius\Component\Attribute\Model\AttributeValueInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ChannelPricingInterface;
use Sylius\Component\Core\Model\ProductImageInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ProductTranslationInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Currency\Model\CurrencyInterface;
use Sylius\Component\Locale\Model\LocaleInterface;
use Sylius\Component\Product\Model\ProductOptionInterface;
use Sylius\Component\Product\Model\ProductOptionTranslationInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use Sylius\Component\Taxonomy\Model\TaxonTranslationInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

class ProductFormatterTest extends TestCase
{
    private RouterInterface $router;
    private ProductFormatter $formatter;

    protected function setUp(): void
    {
        $this->router = $this->createMock(RouterInterface::class);
        $context = new RequestContext('', 'GET', 'shop.example.com', 'https');
        $this->router->method('getContext')->willReturn($context);

        $this->formatter = new ProductFormatter(
            $this->router,
            new ChannelMappingResolver(),
            ['en_US'],
        );
    }

    private function createChannel(string $code = 'DEFAULT', string $currencyCode = 'EUR', array $localeCodes = ['en_US']): ChannelInterface
    {
        $currency = $this->createMock(CurrencyInterface::class);
        $currency->method('getCode')->willReturn($currencyCode);

        $locales = [];
        foreach ($localeCodes as $localeCode) {
            $locale = $this->createMock(LocaleInterface::class);
            $locale->method('getCode')->willReturn($localeCode);
            $locales[] = $locale;
        }

        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn($code);
        $channel->method('getBaseCurrency')->willReturn($currency);
        $channel->method('getLocales')->willReturn(new ArrayCollection($locales));

        return $channel;
    }

    private function createAttributeValue(string $code, mixed $value): AttributeValueInterface
    {
        $attribute = $this->createMock(AttributeInterface::class);
        $attribute->method('getCode')->willReturn($code);
        $attribute->method('getTranslation')->willThrowException(new \RuntimeException('no translation'));

        $attributeValue = $this->createMock(AttributeValueInterface::class);
        $attributeValue->method('getAttribute')->willReturn($attribute);
        $attributeValue->method('getValue')->willReturn($value);

        return $attributeValue;
    }

    private function typedAttributeValue(string $code, string $type, mixed $value, ?string $locale = null, array $configuration = []): AttributeValueInterface
    {
        $attribute = $this->createMock(AttributeInterface::class);
        $attribute->method('getCode')->willReturn($code);
        $attribute->method('getType')->willReturn($type);
        $attribute->method('getConfiguration')->willReturn($configuration);
        $attribute->method('getTranslation')->willThrowException(new \RuntimeException('no translation'));

        $attributeValue = $this->createMock(AttributeValueInterface::class);
        $attributeValue->method('getAttribute')->willReturn($attribute);
        $attributeValue->method('getValue')->willReturn($value);
        $attributeValue->method('getLocaleCode')->willReturn($locale);

        return $attributeValue;
    }

    /**
     * Emporiqa takes attribute values as strings only: one non-string value
     * refused the whole batch of 50 products (Sylius's own fixtures have a
     * percent attribute). Each value is sent as the shop shows it, and a
     * translatable attribute in the payload's own locale.
     */
    public function testAttributeValuesAreTextInThePayloadsLocale(): void
    {
        $locale = $this->createMock(LocaleInterface::class);
        $locale->method('getCode')->willReturn('en_US');
        $channel = $this->createChannel('DEFAULT', 'EUR', ['en_US', 'de_DE']);
        $channel->method('getDefaultLocale')->willReturn($locale);

        $translations = [];
        foreach (['en_US' => 'Cap', 'de_DE' => 'Kappe'] as $code => $name) {
            $translation = $this->createMock(ProductTranslationInterface::class);
            $translation->method('getLocale')->willReturn($code);
            $translation->method('getName')->willReturn($name);
            $translation->method('getSlug')->willReturn(strtolower($name));
            $translations[] = $translation;
        }

        $pricing = $this->createMock(ChannelPricingInterface::class);
        $pricing->method('getPrice')->willReturn(1000);
        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getChannelPricingForChannel')->willReturn($pricing);
        $variant->method('isEnabled')->willReturn(true);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(5);
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection($translations));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getImages')->willReturn(new ArrayCollection());
        $product->method('getAttributes')->willReturn(new ArrayCollection([
            $this->typedAttributeValue('damage_reduction', 'percent', 0.1),
            $this->typedAttributeValue('weight_g', 'integer', 250),
            $this->typedAttributeValue('waterproof', 'checkbox', true),
            $this->typedAttributeValue('released', 'date', new \DateTimeImmutable('2026-03-01')),
            $this->typedAttributeValue('material', 'select', ['uuid-1', 'uuid-2'], null, ['choices' => [
                'uuid-1' => ['en_US' => 'Cotton', 'de_DE' => 'Baumwolle'],
                'uuid-2' => ['en_US' => 'Linen', 'de_DE' => 'Leinen'],
            ]]),
            $this->typedAttributeValue('care', 'text', 'Hand wash', 'en_US'),
            $this->typedAttributeValue('care', 'text', 'Handwäsche', 'de_DE'),
            $this->typedAttributeValue('fit', 'text', 'Regular', 'en_US'),
            $this->typedAttributeValue('origin', 'text', 'France', 'fr_FR'),
        ]));

        $formatter = new ProductFormatter($this->router, new ChannelMappingResolver(), ['en_US', 'de_DE']);
        $attributes = $formatter->format($product)[0]['data']['attributes']['DEFAULT'];

        $this->assertSame([
            'damage_reduction' => '10%',
            'weight_g' => '250',
            'waterproof' => 'yes',
            'released' => '2026-03-01',
            'material' => 'Cotton, Linen',
            'care' => 'Hand wash',
            'fit' => 'Regular',
        ], $attributes['en_US']);
        $this->assertSame('Baumwolle, Leinen', $attributes['de_DE']['material']);
        $this->assertSame('Handwäsche', $attributes['de_DE']['care']);
        $this->assertSame('Regular', $attributes['de_DE']['fit'], 'no German value: the channel default locale\'s, as the shop shows');
        $this->assertArrayNotHasKey('origin', $attributes['en_US'], 'a value in another locale only');
        foreach ($attributes as $values) {
            foreach ($values as $value) {
                $this->assertIsString($value);
            }
        }
    }

    public function testFormatSimpleProduct(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Test Product');
        $translation->method('getDescription')->willReturn('A test product');
        $translation->method('getSlug')->willReturn('test-product');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1999);
        $channelPricing->method('getOriginalPrice')->willReturn(2499);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('TEST-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('TEST');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/en_US/products/test-product');

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $this->assertSame('product.updated', $events[0]['type']);
        $this->assertSame('product-1', $events[0]['data']['identification_number']);
        $this->assertSame('TEST-001', $events[0]['data']['sku']);
        $this->assertSame(['DEFAULT'], $events[0]['data']['channels']);
        $this->assertSame('Test Product', $events[0]['data']['names']['DEFAULT']['en_US']);
        $this->assertSame('A test product', $events[0]['data']['descriptions']['DEFAULT']['en_US']);
        $this->assertSame('available', $events[0]['data']['availability_statuses']['DEFAULT']);
        $this->assertFalse($events[0]['data']['is_parent']);

        // New contract fields default sanely when no attributes are present.
        $this->assertNull($events[0]['data']['max_order_quantities']['DEFAULT']);
        $this->assertTrue($events[0]['data']['available_for_order']);
        $this->assertNull($events[0]['data']['condition']);
        $this->assertFalse($events[0]['data']['is_virtual']);

        // A catalog promotion's price is current, the price before it regular;
        // Sylius's minimum_price (a promotion floor, the merchant's margin) is
        // never sent.
        $this->assertSame(
            [['currency' => 'EUR', 'current_price' => 19.99, 'regular_price' => 24.99]],
            $events[0]['data']['prices']['DEFAULT'],
        );

        $prices = $events[0]['data']['prices']['DEFAULT'];
        $this->assertCount(1, $prices);
        $this->assertSame('EUR', $prices[0]['currency']);
        $this->assertSame(19.99, $prices[0]['current_price']);
        $this->assertSame(24.99, $prices[0]['regular_price']);
    }

    /**
     * The parent row carries the price the product page shows first, which is
     * the first ENABLED variant's (Sylius's DefaultProductVariantResolver),
     * not the first variant's when that one is disabled.
     */
    public function testParentPriceIsTheFirstEnabledVariants(): void
    {
        $channel = $this->createChannel();
        $variants = [];
        foreach ([[10, 5000, false], [11, 3999, true]] as [$id, $price, $enabled]) {
            $pricing = $this->createMock(ChannelPricingInterface::class);
            $pricing->method('getPrice')->willReturn($price);
            $pricing->method('getOriginalPrice')->willReturn(null);
            $variant = $this->createMock(ProductVariantInterface::class);
            $variant->method('getId')->willReturn($id);
            $variant->method('getChannelPricingForChannel')->willReturn($pricing);
            $variant->method('isEnabled')->willReturn($enabled);
            $variant->method('getOptionValues')->willReturn(new ArrayCollection());
            $variants[] = $variant;
        }

        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Mug');
        $translation->method('getSlug')->willReturn('mug');
        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(3);
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection($variants));
        $product->method('getEnabledVariants')->willReturn(new ArrayCollection([$variants[1]]));
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());
        $product->method('getOptions')->willReturn(new ArrayCollection());
        $this->router->method('generate')->willReturn('https://shop.example.com/en_US/products/mug');

        $events = $this->formatter->format($product);

        $this->assertSame(39.99, $events[0]['data']['prices']['DEFAULT'][0]['current_price']);
        // The disabled variant is removed, not sent with its price.
        $this->assertSame(['type' => 'product.deleted', 'data' => ['identification_number' => 'variation-10']], $events[1]);
        $this->assertSame(39.99, $events[2]['data']['prices']['DEFAULT'][0]['current_price']);
    }

    public function testFormatProductWithVariants(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('T-Shirt');
        $translation->method('getDescription')->willReturn('A t-shirt');
        $translation->method('getSlug')->willReturn('t-shirt');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(2999);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant1 = $this->createMock(ProductVariantInterface::class);
        $variant1->method('getId')->willReturn(10);
        $variant1->method('getCode')->willReturn('TSHIRT-S');
        $variant1->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant1->method('isEnabled')->willReturn(true);
        $variant1->method('isTracked')->willReturn(false);
        $variant1->method('getOptionValues')->willReturn(new ArrayCollection());

        $variant2 = $this->createMock(ProductVariantInterface::class);
        $variant2->method('getId')->willReturn(11);
        $variant2->method('getCode')->willReturn('TSHIRT-M');
        $variant2->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant2->method('isEnabled')->willReturn(true);
        $variant2->method('isTracked')->willReturn(false);
        $variant2->method('getOptionValues')->willReturn(new ArrayCollection());

        $optionTranslation = $this->createMock(ProductOptionTranslationInterface::class);
        $optionTranslation->method('getName')->willReturn('Size');

        $option = $this->createMock(ProductOptionInterface::class);
        $option->method('getCode')->willReturn('size');
        $option->method('getTranslation')->willReturn($optionTranslation);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(2);
        $product->method('getCode')->willReturn('TSHIRT');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant1, $variant2]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());
        $product->method('getOptions')->willReturn(new ArrayCollection([$option]));

        $this->router->method('generate')->willReturn('https://shop.example.com/en_US/products/t-shirt');

        $events = $this->formatter->format($product);

        $this->assertCount(3, $events);
        $this->assertTrue($events[0]['data']['is_parent']);
        $this->assertSame('product-2', $events[0]['data']['identification_number']);
        $this->assertSame('TSHIRT', $events[0]['data']['sku']);
        $this->assertSame(['Size'], $events[0]['data']['variation_attributes']['DEFAULT']['en_US']);
        $this->assertSame(['DEFAULT'], $events[0]['data']['channels']);

        $this->assertSame('variation-10', $events[1]['data']['identification_number']);
        $this->assertSame('TSHIRT', $events[1]['data']['parent_sku']);
        foreach (['descriptions', 'categories', 'brands', 'variation_attributes', 'is_parent'] as $inherited) {
            $this->assertArrayNotHasKey($inherited, $events[1]['data'], 'Emporiqa takes ' . $inherited . ' from the parent');
            $this->assertArrayHasKey($inherited, $events[0]['data']);
        }
    }

    public function testVariantUsesItsOwnImagesWithProductFallback(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('T-Shirt');
        $translation->method('getDescription')->willReturn('A t-shirt');
        $translation->method('getSlug')->willReturn('t-shirt');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(2999);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        // variant1 has its own linked image; variant2 has none (falls back).
        $variant1 = $this->createMock(ProductVariantInterface::class);
        $variant1->method('getId')->willReturn(10);
        $variant1->method('getCode')->willReturn('TSHIRT-RED');
        $variant1->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant1->method('isEnabled')->willReturn(true);
        $variant1->method('isTracked')->willReturn(false);
        $variant1->method('getOptionValues')->willReturn(new ArrayCollection());

        $variant2 = $this->createMock(ProductVariantInterface::class);
        $variant2->method('getId')->willReturn(11);
        $variant2->method('getCode')->willReturn('TSHIRT-PLAIN');
        $variant2->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant2->method('isEnabled')->willReturn(true);
        $variant2->method('isTracked')->willReturn(false);
        $variant2->method('getOptionValues')->willReturn(new ArrayCollection());

        $redImage = $this->createMock(ProductImageInterface::class);
        $redImage->method('getPath')->willReturn('red.jpg');
        $redImage->method('hasProductVariant')
            ->willReturnCallback(fn($v) => $v === $variant1);

        $genericImage = $this->createMock(ProductImageInterface::class);
        $genericImage->method('getPath')->willReturn('generic.jpg');
        $genericImage->method('hasProductVariant')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(2);
        $product->method('getCode')->willReturn('TSHIRT');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant1, $variant2]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection([$redImage, $genericImage]));
        $product->method('getOptions')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/en_US/products/t-shirt');

        $events = $this->formatter->format($product);

        $redUrl = 'https://shop.example.com/media/image/red.jpg';
        $genericUrl = 'https://shop.example.com/media/image/generic.jpg';

        // Parent row carries the full product gallery.
        $this->assertSame([$redUrl, $genericUrl], $events[0]['data']['images']['DEFAULT']);
        // Variant with a linked image uses only that image.
        $this->assertSame([$redUrl], $events[1]['data']['images']['DEFAULT']);
        // Variant without a linked image falls back to the full product gallery.
        $this->assertSame([$redUrl, $genericUrl], $events[2]['data']['images']['DEFAULT']);
    }

    public function testEmptyPathImagesAreFilteredAndDoNotSuppressFallback(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('T-Shirt');
        $translation->method('getDescription')->willReturn('A t-shirt');
        $translation->method('getSlug')->willReturn('t-shirt');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(2999);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        // Two variants so the product takes the parent+variant path.
        $variant1 = $this->createMock(ProductVariantInterface::class);
        $variant1->method('getId')->willReturn(10);
        $variant1->method('getCode')->willReturn('TSHIRT-RED');
        $variant1->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant1->method('isEnabled')->willReturn(true);
        $variant1->method('isTracked')->willReturn(false);
        $variant1->method('getOptionValues')->willReturn(new ArrayCollection());

        $variant2 = $this->createMock(ProductVariantInterface::class);
        $variant2->method('getId')->willReturn(11);
        $variant2->method('getCode')->willReturn('TSHIRT-BLUE');
        $variant2->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant2->method('isEnabled')->willReturn(true);
        $variant2->method('isTracked')->willReturn(false);
        $variant2->method('getOptionValues')->willReturn(new ArrayCollection());

        // variant1's only linked image has an empty path: it must be filtered
        // out, and the variant must fall back to the real gallery rather than
        // emitting a single empty-string URL.
        $emptyLinked = $this->createMock(ProductImageInterface::class);
        $emptyLinked->method('getPath')->willReturn('');
        $emptyLinked->method('hasProductVariant')
            ->willReturnCallback(fn($v) => $v === $variant1);

        $galleryImage = $this->createMock(ProductImageInterface::class);
        $galleryImage->method('getPath')->willReturn('gallery.jpg');
        $galleryImage->method('hasProductVariant')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(2);
        $product->method('getCode')->willReturn('TSHIRT');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant1, $variant2]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection([$emptyLinked, $galleryImage]));
        $product->method('getOptions')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/en_US/products/t-shirt');

        $events = $this->formatter->format($product);

        $galleryUrl = 'https://shop.example.com/media/image/gallery.jpg';

        // Parent row: empty-path image filtered out, only the real one remains.
        $this->assertSame([$galleryUrl], $events[0]['data']['images']['DEFAULT']);
        // variant1: empty linked path is filtered, so it falls back to the gallery.
        $this->assertSame([$galleryUrl], $events[1]['data']['images']['DEFAULT']);
    }

    public function testParentOfAllOutOfStockVariantsIsOutOfStock(): void
    {
        // Regression: formatParentProduct previously called
        // getAvailabilityStatus($product) with no variant, so an enabled
        // configurable product whose variants are all out of stock reported
        // the PARENT as 'available'. The backend trusts the parent point's
        // stored availability for search filtering, so it surfaced sold-out
        // products. The parent must now aggregate across variants.
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('T-Shirt');
        $translation->method('getDescription')->willReturn('A t-shirt');
        $translation->method('getSlug')->willReturn('t-shirt');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(2999);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        // Both variants tracked with zero net stock → out of stock.
        $variant1 = $this->createMock(ProductVariantInterface::class);
        $variant1->method('getId')->willReturn(10);
        $variant1->method('getCode')->willReturn('TSHIRT-S');
        $variant1->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant1->method('isEnabled')->willReturn(true);
        $variant1->method('isTracked')->willReturn(true);
        $variant1->method('getOnHand')->willReturn(0);
        $variant1->method('getOnHold')->willReturn(0);
        $variant1->method('getOptionValues')->willReturn(new ArrayCollection());

        $variant2 = $this->createMock(ProductVariantInterface::class);
        $variant2->method('getId')->willReturn(11);
        $variant2->method('getCode')->willReturn('TSHIRT-M');
        $variant2->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant2->method('isEnabled')->willReturn(true);
        $variant2->method('isTracked')->willReturn(true);
        $variant2->method('getOnHand')->willReturn(0);
        $variant2->method('getOnHold')->willReturn(0);
        $variant2->method('getOptionValues')->willReturn(new ArrayCollection());

        $optionTranslation = $this->createMock(ProductOptionTranslationInterface::class);
        $optionTranslation->method('getName')->willReturn('Size');

        $option = $this->createMock(ProductOptionInterface::class);
        $option->method('getCode')->willReturn('size');
        $option->method('getTranslation')->willReturn($optionTranslation);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(2);
        $product->method('getCode')->willReturn('TSHIRT');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant1, $variant2]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());
        $product->method('getOptions')->willReturn(new ArrayCollection([$option]));

        $this->router->method('generate')->willReturn('https://shop.example.com/en_US/products/t-shirt');

        $events = $this->formatter->format($product);

        $this->assertTrue($events[0]['data']['is_parent']);
        $this->assertSame('out_of_stock', $events[0]['data']['availability_statuses']['DEFAULT']);
        // Sanity: a tracked variant at zero is itself out of stock.
        $this->assertSame('out_of_stock', $events[1]['data']['availability_statuses']['DEFAULT']);
    }

    public function testParentWithOneAvailableVariantIsAvailable(): void
    {
        // Counterpart: one in-stock variant makes the parent available.
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('T-Shirt');
        $translation->method('getDescription')->willReturn('A t-shirt');
        $translation->method('getSlug')->willReturn('t-shirt');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(2999);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $soldOut = $this->createMock(ProductVariantInterface::class);
        $soldOut->method('getId')->willReturn(10);
        $soldOut->method('getCode')->willReturn('TSHIRT-S');
        $soldOut->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $soldOut->method('isEnabled')->willReturn(true);
        $soldOut->method('isTracked')->willReturn(true);
        $soldOut->method('getOnHand')->willReturn(0);
        $soldOut->method('getOnHold')->willReturn(0);
        $soldOut->method('getOptionValues')->willReturn(new ArrayCollection());

        $inStock = $this->createMock(ProductVariantInterface::class);
        $inStock->method('getId')->willReturn(11);
        $inStock->method('getCode')->willReturn('TSHIRT-M');
        $inStock->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $inStock->method('isEnabled')->willReturn(true);
        $inStock->method('isTracked')->willReturn(true);
        $inStock->method('getOnHand')->willReturn(5);
        $inStock->method('getOnHold')->willReturn(0);
        $inStock->method('getOptionValues')->willReturn(new ArrayCollection());

        $optionTranslation = $this->createMock(ProductOptionTranslationInterface::class);
        $optionTranslation->method('getName')->willReturn('Size');

        $option = $this->createMock(ProductOptionInterface::class);
        $option->method('getCode')->willReturn('size');
        $option->method('getTranslation')->willReturn($optionTranslation);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(2);
        $product->method('getCode')->willReturn('TSHIRT');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$soldOut, $inStock]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());
        $product->method('getOptions')->willReturn(new ArrayCollection([$option]));

        $this->router->method('generate')->willReturn('https://shop.example.com/en_US/products/t-shirt');

        $events = $this->formatter->format($product);

        $this->assertTrue($events[0]['data']['is_parent']);
        $this->assertSame('available', $events[0]['data']['availability_statuses']['DEFAULT']);
    }

    public function testFormatForDeletion(): void
    {
        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getId')->willReturn(10);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));

        $events = $this->formatter->formatForDeletion($product);

        $this->assertCount(2, $events);
        $this->assertSame('product.deleted', $events[0]['type']);
        $this->assertSame('product-1', $events[0]['data']['identification_number']);
        $this->assertArrayNotHasKey('language', $events[0]['data']);
        $this->assertSame('product.deleted', $events[1]['type']);
        $this->assertSame('variation-10', $events[1]['data']['identification_number']);
        $this->assertArrayNotHasKey('language', $events[1]['data']);
    }

    public function testFormatVariantForDeletion(): void
    {
        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getId')->willReturn(10);

        $product = $this->createMock(ProductInterface::class);

        $events = $this->formatter->formatVariantForDeletion($variant, $product);

        $this->assertCount(1, $events);
        $this->assertSame('product.deleted', $events[0]['type']);
        $this->assertSame('variation-10', $events[0]['data']['identification_number']);
        $this->assertArrayNotHasKey('language', $events[0]['data']);
    }

    public function testFormatMultiLanguageConsolidated(): void
    {
        $formatter = new ProductFormatter($this->router, new ChannelMappingResolver(), ['en_US', 'de_DE']);

        $translationEn = $this->createMock(ProductTranslationInterface::class);
        $translationEn->method('getLocale')->willReturn('en_US');
        $translationEn->method('getName')->willReturn('Product');
        $translationEn->method('getDescription')->willReturn('Description');
        $translationEn->method('getSlug')->willReturn('product');

        $translationDe = $this->createMock(ProductTranslationInterface::class);
        $translationDe->method('getLocale')->willReturn('de_DE');
        $translationDe->method('getName')->willReturn('Produkt');
        $translationDe->method('getDescription')->willReturn('Beschreibung');
        $translationDe->method('getSlug')->willReturn('produkt');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel('DEFAULT', 'EUR', ['en_US', 'de_DE']);

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('P-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('P');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translationEn, $translationDe]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/products/product');

        $events = $formatter->format($product);

        // Consolidated: one event with both languages
        $this->assertCount(1, $events);
        $this->assertSame('Product', $events[0]['data']['names']['DEFAULT']['en_US']);
        $this->assertSame('Produkt', $events[0]['data']['names']['DEFAULT']['de_DE']);
    }

    public function testFormatProductOutOfStock(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Out of Stock Product');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('oos');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('OOS-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(true);
        $variant->method('getOnHand')->willReturn(0);
        $variant->method('getOnHold')->willReturn(0);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('OOS');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/oos');

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $this->assertSame('out_of_stock', $events[0]['data']['availability_statuses']['DEFAULT']);
        $this->assertSame(0, $events[0]['data']['stock_quantities']['DEFAULT']);
    }

    public function testCategoriesSingleLanguage(): void
    {
        $taxonTranslation = $this->createMock(TaxonTranslationInterface::class);
        $taxonTranslation->method('getName')->willReturn('Laptops');

        $taxon = $this->createMock(TaxonInterface::class);
        $taxon->method('isRoot')->willReturn(false);
        $taxon->method('getParent')->willReturn(null);
        $taxon->method('getTranslation')->willReturn($taxonTranslation);

        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Laptop');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('laptop');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(100000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('LAP-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('LAP');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn($taxon);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/laptop');

        $events = $this->formatter->format($product);

        $this->assertSame(['Laptops'], $events[0]['data']['categories']['DEFAULT']['en_US']);
    }

    public function testCategoriesMultiLanguage(): void
    {
        $formatter = new ProductFormatter($this->router, new ChannelMappingResolver(), ['en_US', 'de_DE']);

        $taxonTranslationEn = $this->createMock(TaxonTranslationInterface::class);
        $taxonTranslationEn->method('getName')->willReturn('Laptops');

        $taxonTranslationDe = $this->createMock(TaxonTranslationInterface::class);
        $taxonTranslationDe->method('getName')->willReturn('Laptops DE');

        $taxon = $this->createMock(TaxonInterface::class);
        $taxon->method('isRoot')->willReturn(false);
        $taxon->method('getParent')->willReturn(null);
        $taxon->method('getTranslation')->willReturnMap([
            ['en_US', $taxonTranslationEn],
            ['de_DE', $taxonTranslationDe],
        ]);

        $translationEn = $this->createMock(ProductTranslationInterface::class);
        $translationEn->method('getLocale')->willReturn('en_US');
        $translationEn->method('getName')->willReturn('Laptop');
        $translationEn->method('getDescription')->willReturn('');
        $translationEn->method('getSlug')->willReturn('laptop');

        $translationDe = $this->createMock(ProductTranslationInterface::class);
        $translationDe->method('getLocale')->willReturn('de_DE');
        $translationDe->method('getName')->willReturn('Laptop DE');
        $translationDe->method('getDescription')->willReturn('');
        $translationDe->method('getSlug')->willReturn('laptop-de');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(100000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel('DEFAULT', 'EUR', ['en_US', 'de_DE']);

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('LAP-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('LAP');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translationEn, $translationDe]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn($taxon);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/laptop');

        $events = $formatter->format($product);

        $this->assertSame(['Laptops'], $events[0]['data']['categories']['DEFAULT']['en_US']);
        $this->assertSame(['Laptops DE'], $events[0]['data']['categories']['DEFAULT']['de_DE']);
    }

    public function testVariationAttributesTranslatedPerLanguage(): void
    {
        $formatter = new ProductFormatter($this->router, new ChannelMappingResolver(), ['en_US', 'de_DE']);

        $translationEn = $this->createMock(ProductTranslationInterface::class);
        $translationEn->method('getLocale')->willReturn('en_US');
        $translationEn->method('getName')->willReturn('Jacket');
        $translationEn->method('getDescription')->willReturn('');
        $translationEn->method('getSlug')->willReturn('jacket');

        $translationDe = $this->createMock(ProductTranslationInterface::class);
        $translationDe->method('getLocale')->willReturn('de_DE');
        $translationDe->method('getName')->willReturn('Jacke');
        $translationDe->method('getDescription')->willReturn('');
        $translationDe->method('getSlug')->willReturn('jacke');

        $optionTranslationEn = $this->createMock(ProductOptionTranslationInterface::class);
        $optionTranslationEn->method('getName')->willReturn('Color');

        $optionTranslationDe = $this->createMock(ProductOptionTranslationInterface::class);
        $optionTranslationDe->method('getName')->willReturn('Farbe');

        $option = $this->createMock(ProductOptionInterface::class);
        $option->method('getCode')->willReturn('color');
        $option->method('getTranslation')->willReturnMap([
            ['en_US', $optionTranslationEn],
            ['de_DE', $optionTranslationDe],
        ]);

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(5000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel('DEFAULT', 'EUR', ['en_US', 'de_DE']);

        $variant1 = $this->createMock(ProductVariantInterface::class);
        $variant1->method('getId')->willReturn(10);
        $variant1->method('getCode')->willReturn('JACKET-RED');
        $variant1->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant1->method('isEnabled')->willReturn(true);
        $variant1->method('isTracked')->willReturn(false);
        $variant1->method('getOptionValues')->willReturn(new ArrayCollection());

        $variant2 = $this->createMock(ProductVariantInterface::class);
        $variant2->method('getId')->willReturn(11);
        $variant2->method('getCode')->willReturn('JACKET-BLUE');
        $variant2->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant2->method('isEnabled')->willReturn(true);
        $variant2->method('isTracked')->willReturn(false);
        $variant2->method('getOptionValues')->willReturn(new ArrayCollection());

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(5);
        $product->method('getCode')->willReturn('JACKET');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translationEn, $translationDe]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant1, $variant2]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());
        $product->method('getOptions')->willReturn(new ArrayCollection([$option]));

        $this->router->method('generate')->willReturn('https://shop.example.com/jacket');

        $events = $formatter->format($product);

        // Parent product has translated variation_attributes
        $this->assertSame(['Color'], $events[0]['data']['variation_attributes']['DEFAULT']['en_US']);
        $this->assertSame(['Farbe'], $events[0]['data']['variation_attributes']['DEFAULT']['de_DE']);

        // A variation does not send variation_attributes: Emporiqa fixes it.
        $this->assertArrayNotHasKey('variation_attributes', $events[1]['data']);
    }

    public function testSimpleProductEmptyVariationAttributes(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Simple Product');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('simple');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('SIM-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('SIM');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/simple');

        $events = $this->formatter->format($product);

        $varAttrs = $events[0]['data']['variation_attributes'];
        $this->assertInstanceOf(\stdClass::class, $varAttrs);
    }

    public function testMultiChannelMultiLanguageCategoriesAndVariationAttributes(): void
    {
        $formatter = new ProductFormatter(
            $this->router,
            new ChannelMappingResolver(),
            ['en_US', 'de_DE'],
        );

        $translationEn = $this->createMock(ProductTranslationInterface::class);
        $translationEn->method('getLocale')->willReturn('en_US');
        $translationEn->method('getName')->willReturn('Jacket');
        $translationEn->method('getDescription')->willReturn('');
        $translationEn->method('getSlug')->willReturn('jacket');

        $translationDe = $this->createMock(ProductTranslationInterface::class);
        $translationDe->method('getLocale')->willReturn('de_DE');
        $translationDe->method('getName')->willReturn('Jacke');
        $translationDe->method('getDescription')->willReturn('');
        $translationDe->method('getSlug')->willReturn('jacke');

        $taxonTranslationEn = $this->createMock(TaxonTranslationInterface::class);
        $taxonTranslationEn->method('getName')->willReturn('Outerwear');
        $taxonTranslationDe = $this->createMock(TaxonTranslationInterface::class);
        $taxonTranslationDe->method('getName')->willReturn('Oberbekleidung');

        $taxon = $this->createMock(TaxonInterface::class);
        $taxon->method('isRoot')->willReturn(false);
        $taxon->method('getParent')->willReturn(null);
        $taxon->method('getTranslation')->willReturnMap([
            ['en_US', $taxonTranslationEn],
            ['de_DE', $taxonTranslationDe],
        ]);

        $optionTranslationEn = $this->createMock(ProductOptionTranslationInterface::class);
        $optionTranslationEn->method('getName')->willReturn('Size');
        $optionTranslationDe = $this->createMock(ProductOptionTranslationInterface::class);
        $optionTranslationDe->method('getName')->willReturn('Größe');

        $option = $this->createMock(ProductOptionInterface::class);
        $option->method('getCode')->willReturn('size');
        $option->method('getTranslation')->willReturnMap([
            ['en_US', $optionTranslationEn],
            ['de_DE', $optionTranslationDe],
        ]);

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(5000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $webChannel = $this->createChannel('WEB', 'EUR', ['en_US', 'de_DE']);
        $b2bChannel = $this->createChannel('B2B', 'USD', ['en_US']);

        $variant1 = $this->createMock(ProductVariantInterface::class);
        $variant1->method('getId')->willReturn(10);
        $variant1->method('getCode')->willReturn('JACKET-S');
        $variant1->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant1->method('isEnabled')->willReturn(true);
        $variant1->method('isTracked')->willReturn(false);
        $variant1->method('getOptionValues')->willReturn(new ArrayCollection());

        $variant2 = $this->createMock(ProductVariantInterface::class);
        $variant2->method('getId')->willReturn(11);
        $variant2->method('getCode')->willReturn('JACKET-M');
        $variant2->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant2->method('isEnabled')->willReturn(true);
        $variant2->method('isTracked')->willReturn(false);
        $variant2->method('getOptionValues')->willReturn(new ArrayCollection());

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(5);
        $product->method('getCode')->willReturn('JACKET');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translationEn, $translationDe]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$webChannel, $b2bChannel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant1, $variant2]));
        $product->method('getMainTaxon')->willReturn($taxon);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());
        $product->method('getOptions')->willReturn(new ArrayCollection([$option]));

        $this->router->method('generate')->willReturn('https://shop.example.com/jacket');

        $events = $formatter->format($product);

        $parent = $events[0]['data'];

        // WEB channel has both en and de
        $this->assertSame(['Outerwear'], $parent['categories']['WEB']['en_US']);
        $this->assertSame(['Oberbekleidung'], $parent['categories']['WEB']['de_DE']);
        $this->assertSame(['Size'], $parent['variation_attributes']['WEB']['en_US']);
        $this->assertSame(['Größe'], $parent['variation_attributes']['WEB']['de_DE']);

        // B2B channel has only en (channel has only en_US locale)
        $this->assertSame(['Outerwear'], $parent['categories']['B2B']['en_US']);
        $this->assertArrayNotHasKey('de_DE', $parent['categories']['B2B']);
        $this->assertSame(['Size'], $parent['variation_attributes']['B2B']['en_US']);
        $this->assertArrayNotHasKey('de_DE', $parent['variation_attributes']['B2B']);

        // A variation's categories come from its parent on Emporiqa's side.
        $variantData = $events[1]['data'];
        $this->assertArrayNotHasKey('categories', $variantData);
        $this->assertArrayNotHasKey('variation_attributes', $variantData);
        $this->assertSame(['WEB', 'B2B'], $variantData['channels']);
    }

    public function testFormatWithChannelMapping(): void
    {
        $formatter = new ProductFormatter(
            $this->router,
            new ChannelMappingResolver(),
            ['en_US'],
        );

        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Product');
        $translation->method('getDescription')->willReturn('Desc');
        $translation->method('getSlug')->willReturn('product');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel1 = $this->createChannel('WEB', 'EUR');
        $channel2 = $this->createChannel('B2B', 'USD');

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('P-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('P');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel1, $channel2]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/product');

        $events = $formatter->format($product);

        $this->assertCount(1, $events);
        $this->assertSame(['WEB', 'B2B'], $events[0]['data']['channels']);
        $this->assertArrayHasKey('WEB', $events[0]['data']['names']);
        $this->assertArrayHasKey('B2B', $events[0]['data']['names']);
        $this->assertSame('EUR', $events[0]['data']['prices']['WEB'][0]['currency']);
        $this->assertSame('USD', $events[0]['data']['prices']['B2B'][0]['currency']);
    }

    public function testFormatAutoDetectsMultipleChannels(): void
    {
        $ch1 = $this->createMock(\Sylius\Component\Channel\Model\ChannelInterface::class);
        $ch1->method('getCode')->willReturn('default');
        $ch2 = $this->createMock(\Sylius\Component\Channel\Model\ChannelInterface::class);
        $ch2->method('getCode')->willReturn('B2B');
        $ch3 = $this->createMock(\Sylius\Component\Channel\Model\ChannelInterface::class);
        $ch3->method('getCode')->willReturn('WHOLESALE');

        $channelRepo = $this->createMock(\Sylius\Component\Channel\Repository\ChannelRepositoryInterface::class);
        $channelRepo->method('findAll')->willReturn([$ch1, $ch2, $ch3]);

        $formatter = new ProductFormatter(
            $this->router,
            new ChannelMappingResolver($channelRepo),
            ['en_US'],
            '',
            'brand',
        );

        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Test');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('test');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $defaultChannel = $this->createChannel('default', 'EUR');
        $b2bChannel = $this->createChannel('B2B', 'USD');

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('T-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('T');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$defaultChannel, $b2bChannel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/test');

        $events = $formatter->format($product);

        $this->assertSame(['default', 'B2B'], $events[0]['data']['channels']);
    }

    public function testFormatSingleAutoDetectedChannelUsesDefault(): void
    {
        $ch1 = $this->createMock(\Sylius\Component\Channel\Model\ChannelInterface::class);
        $ch1->method('getCode')->willReturn('default');

        $channelRepo = $this->createMock(\Sylius\Component\Channel\Repository\ChannelRepositoryInterface::class);
        $channelRepo->method('findAll')->willReturn([$ch1]);

        $formatter = new ProductFormatter(
            $this->router,
            new ChannelMappingResolver($channelRepo),
            ['en_US'],
            '',
            'brand',
        );

        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Single');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('single');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(500);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel('default', 'EUR');

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('S-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('S');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/single');

        $events = $formatter->format($product);

        // Single channel → uses channel code directly
        $this->assertSame(['default'], $events[0]['data']['channels']);
    }

    public function testFormatProductInNoChannelIsDeleted(): void
    {
        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('isEnabled')->willReturn(true);
        $product->method('getChannels')->willReturn(new ArrayCollection());

        $events = $this->formatter->format($product);

        $this->assertSame([['type' => 'product.deleted', 'data' => ['identification_number' => 'product-1']]], $events);
    }

    /**
     * A disabled product's page is a 404 in the shop: it is removed from
     * Emporiqa (product and variation rows), not kept as out of stock.
     */
    public function testFormatDisabledProductIsDeleted(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Disabled');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('disabled');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('DIS-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('DIS');
        $product->method('isEnabled')->willReturn(false);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/disabled');
        $variant->method('getId')->willReturn(7);

        $events = $this->formatter->format($product);

        $this->assertSame([
            ['type' => 'product.deleted', 'data' => ['identification_number' => 'product-1']],
            ['type' => 'product.deleted', 'data' => ['identification_number' => 'variation-7']],
        ], $events);
    }

    public function testFormatDisabledVariantIsOutOfStock(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Product');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('product');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('V-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(false);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('V');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/product');

        $events = $this->formatter->format($product);

        $this->assertSame('out_of_stock', $events[0]['data']['availability_statuses']['DEFAULT']);
    }

    public function testFormatDescriptionNullDefaultsToEmptyString(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('No Desc');
        $translation->method('getDescription')->willReturn(null);
        $translation->method('getSlug')->willReturn('no-desc');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('ND-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('ND');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/no-desc');

        $events = $this->formatter->format($product);

        $this->assertSame('', $events[0]['data']['descriptions']['DEFAULT']['en_US']);
    }

    /**
     * Sylius stores JPY in hundredths like every currency (MoneyType divisor
     * 100), so 199900 is 1,999 JPY, never 199,900 JPY.
     */
    public function testFormatWithJPYCurrencyDividesSyliusHundredths(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('JPY Product');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('jpy');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(199900);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel('JAPAN', 'JPY');

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('JPY-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('JPY');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/jpy');

        $events = $this->formatter->format($product);

        $this->assertSame(1999.0, $events[0]['data']['prices']['JAPAN'][0]['current_price']);
        $this->assertSame('JPY', $events[0]['data']['prices']['JAPAN'][0]['currency']);
    }

    public function testFormatSkipsLocalesWithMissingTranslation(): void
    {
        $formatter = new ProductFormatter($this->router, new ChannelMappingResolver(), ['en_US', 'de_DE']);

        $translationEn = $this->createMock(ProductTranslationInterface::class);
        $translationEn->method('getLocale')->willReturn('en_US');
        $translationEn->method('getName')->willReturn('Product');
        $translationEn->method('getDescription')->willReturn('Desc');
        $translationEn->method('getSlug')->willReturn('product');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel('DEFAULT', 'EUR', ['en_US', 'de_DE']);

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('P-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('P');
        $product->method('isEnabled')->willReturn(true);
        // Only en_US translation, no de_DE
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translationEn]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/product');

        $events = $formatter->format($product);

        $this->assertArrayHasKey('en_US', $events[0]['data']['names']['DEFAULT']);
        $this->assertArrayNotHasKey('de_DE', $events[0]['data']['names']['DEFAULT']);
    }

    public function testFormatFreeProductPriceZero(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Free Sample');
        $translation->method('getDescription')->willReturn('A free product');
        $translation->method('getSlug')->willReturn('free-sample');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(0);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('FREE-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('FREE');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/free-sample');

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $prices = $events[0]['data']['prices']['DEFAULT'];
        $this->assertCount(1, $prices);
        $this->assertEquals(0.0, $prices[0]['current_price']);
        $this->assertEquals(0.0, $prices[0]['regular_price']);
        $this->assertSame('EUR', $prices[0]['currency']);
    }

    public function testFormatFreeProductWithOriginalPrice(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Sale Product');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('sale');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(0);
        $channelPricing->method('getOriginalPrice')->willReturn(1999);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('SALE-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('SALE');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/sale');

        $events = $this->formatter->format($product);

        $prices = $events[0]['data']['prices']['DEFAULT'];
        $this->assertCount(1, $prices);
        $this->assertEquals(0.0, $prices[0]['current_price']);
        $this->assertSame(19.99, $prices[0]['regular_price']);
    }

    public function testAutoDetectSkipsChannelsWithNullCode(): void
    {
        $ch1 = $this->createMock(\Sylius\Component\Channel\Model\ChannelInterface::class);
        $ch1->method('getCode')->willReturn('default');

        $ch2 = $this->createMock(\Sylius\Component\Channel\Model\ChannelInterface::class);
        $ch2->method('getCode')->willReturn(null);

        $ch3 = $this->createMock(\Sylius\Component\Channel\Model\ChannelInterface::class);
        $ch3->method('getCode')->willReturn('B2B');

        $channelRepo = $this->createMock(\Sylius\Component\Channel\Repository\ChannelRepositoryInterface::class);
        $channelRepo->method('findAll')->willReturn([$ch1, $ch2, $ch3]);

        $formatter = new ProductFormatter(
            $this->router,
            new ChannelMappingResolver($channelRepo),
            ['en_US'],
            '',
            'brand',
        );

        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Test');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('test');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $defaultChannel = $this->createChannel('default', 'EUR');
        $b2bChannel = $this->createChannel('B2B', 'USD');

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('T-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('T');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$defaultChannel, $b2bChannel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/test');

        $events = $formatter->format($product);

        // Null-code channel is skipped, so we get "default" and "B2B"
        $this->assertSame(['default', 'B2B'], $events[0]['data']['channels']);
    }

    public function testFormatProductWithNullCode(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('No Code');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('no-code');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn(null);
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn(null);
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/no-code');

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $this->assertSame('', $events[0]['data']['sku']);
    }

    public function testFormatVariantNoPriceReturnsEmptyPrices(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('No Price');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('no-price');

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('NP-001');
        $variant->method('getChannelPricingForChannel')->willReturn(null);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('NP');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/no-price');

        $events = $this->formatter->format($product);

        $this->assertEmpty($events[0]['data']['prices']['DEFAULT']);
    }

    public function testFormatReadsMaxOrderQuantityFromAttribute(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Capped Product');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('capped');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('CAP-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('CAP');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection([
            $this->createAttributeValue('max_order_qty', '5'),
            $this->createAttributeValue('condition', 'refurbished'),
            $this->createAttributeValue('virtual', true),
        ]));
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/capped');

        $events = $this->formatter->format($product);

        $this->assertSame(5, $events[0]['data']['max_order_quantities']['DEFAULT']);
        $this->assertSame('refurbished', $events[0]['data']['condition']);
        $this->assertTrue($events[0]['data']['is_virtual']);
        $this->assertTrue($events[0]['data']['available_for_order']);
    }

    /**
     * A non-positive max-order-quantity (0 or negative) is meaningless — 0
     * would make the product un-orderable — so it is reported as null (no
     * limit), matching the WooCommerce contract.
     */
    #[DataProvider('nonPositiveMaxOrderQuantityProvider')]
    public function testNonPositiveMaxOrderQuantityIsTreatedAsNoLimit(mixed $stored): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Zero Cap');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('zero-cap');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('ZERO-001');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('ZERO');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection([
            $this->createAttributeValue('max_order_qty', $stored),
        ]));
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/zero-cap');

        $events = $this->formatter->format($product);

        $this->assertNull($events[0]['data']['max_order_quantities']['DEFAULT']);
    }

    public static function nonPositiveMaxOrderQuantityProvider(): array
    {
        return [
            'int zero' => [0],
            'int negative' => [-3],
            'string zero' => ['0'],
            'string negative' => ['-3'],
        ];
    }

    public function testDisabledProductIsNotSentForOrder(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('Disabled');
        $translation->method('getDescription')->willReturn('');
        $translation->method('getSlug')->willReturn('disabled-order');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(1000);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('DIS-002');
        $variant->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant->method('isEnabled')->willReturn(true);
        $variant->method('isTracked')->willReturn(false);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(1);
        $product->method('getCode')->willReturn('DIS');
        $product->method('isEnabled')->willReturn(false);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection());
        $product->method('getImages')->willReturn(new ArrayCollection());

        $this->router->method('generate')->willReturn('https://shop.example.com/disabled-order');

        $events = $this->formatter->format($product);

        $this->assertSame(['product.deleted'], array_unique(array_column($events, 'type')));
    }

    public function testVariantPayloadIncludesMaxOrderAndContractFields(): void
    {
        $translation = $this->createMock(ProductTranslationInterface::class);
        $translation->method('getLocale')->willReturn('en_US');
        $translation->method('getName')->willReturn('T-Shirt');
        $translation->method('getDescription')->willReturn('A t-shirt');
        $translation->method('getSlug')->willReturn('t-shirt');

        $channelPricing = $this->createMock(ChannelPricingInterface::class);
        $channelPricing->method('getPrice')->willReturn(2999);
        $channelPricing->method('getOriginalPrice')->willReturn(null);

        $channel = $this->createChannel();

        $variant1 = $this->createMock(ProductVariantInterface::class);
        $variant1->method('getId')->willReturn(10);
        $variant1->method('getCode')->willReturn('TSHIRT-S');
        $variant1->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant1->method('isEnabled')->willReturn(true);
        $variant1->method('isTracked')->willReturn(false);
        $variant1->method('getOptionValues')->willReturn(new ArrayCollection());

        $variant2 = $this->createMock(ProductVariantInterface::class);
        $variant2->method('getId')->willReturn(11);
        $variant2->method('getCode')->willReturn('TSHIRT-M');
        $variant2->method('getChannelPricingForChannel')->willReturn($channelPricing);
        $variant2->method('isEnabled')->willReturn(true);
        $variant2->method('isTracked')->willReturn(false);
        $variant2->method('getOptionValues')->willReturn(new ArrayCollection());

        $option = $this->createMock(ProductOptionInterface::class);
        $option->method('getCode')->willReturn('size');
        $option->method('getTranslation')->willThrowException(new \RuntimeException('no translation'));

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(2);
        $product->method('getCode')->willReturn('TSHIRT');
        $product->method('isEnabled')->willReturn(true);
        $product->method('getTranslations')->willReturn(new ArrayCollection([$translation]));
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel]));
        $product->method('getVariants')->willReturn(new ArrayCollection([$variant1, $variant2]));
        $product->method('getMainTaxon')->willReturn(null);
        $product->method('getAttributes')->willReturn(new ArrayCollection([
            $this->createAttributeValue('max_order_qty', 7),
        ]));
        $product->method('getImages')->willReturn(new ArrayCollection());
        $product->method('getOptions')->willReturn(new ArrayCollection([$option]));

        $variant1->method('getProduct')->willReturn($product);
        $variant2->method('getProduct')->willReturn($product);

        $this->router->method('generate')->willReturn('https://shop.example.com/t-shirt');

        $events = $this->formatter->format($product);

        // Parent and variant both carry the contract fields.
        $parent = $events[0]['data'];
        $this->assertSame(7, $parent['max_order_quantities']['DEFAULT']);
        $this->assertTrue($parent['available_for_order']);
        $this->assertNull($parent['condition']);
        $this->assertFalse($parent['is_virtual']);

        $variant = $events[1]['data'];
        $this->assertSame('variation-10', $variant['identification_number']);
        $this->assertSame(7, $variant['max_order_quantities']['DEFAULT']);
        $this->assertTrue($variant['available_for_order']);
        $this->assertNull($variant['condition']);
        $this->assertFalse($variant['is_virtual']);
    }
}
