<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Tests\Service;

use Emporiqa\SyliusPlugin\Service\ChannelMappingResolver;
use Emporiqa\SyliusPlugin\Service\PlainText;
use Emporiqa\SyliusPlugin\Service\ProductFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Product;
use Sylius\Component\Core\Model\ProductImage;
use Sylius\Component\Core\Model\ProductTranslation;
use Sylius\Component\Core\Model\ProductVariant;
use Sylius\Component\Locale\Model\Locale;
use Sylius\Component\Product\Model\ProductAttribute;
use Sylius\Component\Product\Model\ProductAttributeTranslation;
use Sylius\Component\Product\Model\ProductAttributeValue;
use Sylius\Component\Product\Model\ProductVariantTranslation;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Shops other than one language on one domain, with Sylius's own entities and Symfony's router. */
class ProductFormatterShopsTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<?string>, list<string>}> default_uri, current address, hostname per channel, address per link */
    public static function shops(): iterable
    {
        $admin = 'https://admin.shop.com';
        yield 'a domain per channel' => ['https://shop.de', $admin, ['shop.de', 'shop.fr'], ['https://shop.de', 'https://shop.fr']];
        yield 'no hostname' => ['https://shop.de', $admin, [null, null], ['https://shop.de', 'https://shop.de']];
        yield 'one channel, hostname of an old address' => ['https://shop.de', $admin, ['staging.shop.de'], ['https://shop.de']];
        yield 'fixture hostnames on a real shop' => ['https://shop.de', $admin, ['localhost', 'fashion_web.localhost'], ['https://shop.de', 'https://shop.de']];
        yield 'an address in place of a hostname' => ['https://shop.de', $admin, ['https://shop.fr/', 'shop.fr:8080'], ['https://shop.de', 'https://shop.de']];
        yield 'subfolder, http and port kept' => ['http://shop.de:8080/store', $admin, ['shop.de', 'shop.fr'], ['http://shop.de:8080/store', 'http://shop.fr:8080/store']];
        yield 'www in default_uri only' => ['https://www.shop.de', $admin, ['shop.de', 'www.shop.fr'], ['https://www.shop.de', 'https://www.shop.fr']];
        yield 'one channel, www in default_uri only' => ['https://www.shop.de', $admin, ['shop.de'], ['https://www.shop.de']];
        yield 'internal hostnames behind one domain' => ['https://shop.com', 'https://shop.com', ['de.internal', 'fr.internal'], ['https://shop.com', 'https://shop.com']];
        yield 'local shop on a port' => ['http://localhost:8000', 'http://localhost:8000', ['localhost', 'fr.localhost'], ['http://localhost:8000', 'http://localhost:8000']];
        yield 'default_uri not set' => ['', 'https://shop.de', ['localhost'], ['https://shop.de']];
        yield 'default_uri not set, a domain per channel' => ['', 'https://shop.de', ['shop.de', 'shop.fr'], ['https://shop.de', 'https://shop.de']];
    }

    #[DataProvider('shops')]
    public function testLinksGoToTheChannelsOwnAddress(string $defaultUri, string $current, array $hostnames, array $expected): void
    {
        $channels = array_map(fn (int $i): Channel => $this->channel('c' . $i, ['en_US'], $hostnames[$i]), array_keys($hostnames));
        $product = $this->product(['en_US' => 'Mug'], $channels);
        $router = $this->router($current);

        $links = $this->formatter($channels, ['en_US'], $router, RequestContext::fromUri($defaultUri))->format($product)[0]['data']['links'];

        $this->assertSame(
            array_map(fn (string $address): string => $address . '/en_US/products/mug', $expected),
            array_column(array_values($links), 'en_US'),
        );
        $this->assertSame(parse_url($current, \PHP_URL_HOST), $router->getContext()->getHost());
    }

    /** A disabled channel's hostname may be anything, so it does not show that the hostnames are the public ones. */
    public function testADisabledChannelsHostnameIsNoProof(): void
    {
        $channels = [$this->channel('old', ['en_US'], 'shop.de'), $this->channel('fr', ['en_US'], 'fr.internal')];
        $channels[0]->setEnabled(false);

        $links = $this->formatter($channels, ['en_US'], $this->router('https://shop.de'), RequestContext::fromUri('https://shop.de'))
            ->format($this->product(['en_US' => 'Mug'], $channels))[0]['data']['links'];

        $this->assertSame('https://shop.de/en_US/products/mug', $links['fr']['en_US']);
    }

    public function testImagesDoNotGoToTheAdminsHost(): void
    {
        $image = new ProductImage();
        $image->setPath('a/b.jpg');
        $channels = [$this->channel('web', ['en_US'], null)];
        $product = $this->product(['en_US' => 'Mug'], $channels);
        $product->addImage($image);

        $data = $this->formatter($channels, ['en_US'], $this->router('https://admin.shop.com'), RequestContext::fromUri('https://shop.de'))->format($product)[0]['data'];

        $this->assertSame(['https://shop.de/media/image/a/b.jpg'], $data['images']['web']);
    }

    public function testTwoLocalesOfOneLanguageEachGetTheirOwnText(): void
    {
        $channels = [$this->channel('web', ['en_US', 'en_GB'], null)];
        $formatter = $this->formatter($channels, ['en_US', 'en_GB']);

        $data = $formatter->format($this->product(['en_US' => 'Pants', 'en_GB' => 'Trousers'], $channels))[0]['data'];
        $this->assertSame(['en_US' => 'Pants', 'en_GB' => 'Trousers'], $data['names']['web']);
        $this->assertStringEndsWith('/en_GB/products/trousers', $data['links']['web']['en_GB']);

        $data = $formatter->format($this->product(['en_US' => 'Pants'], $channels))[0]['data'];
        $this->assertSame(['en_US' => 'Pants', 'en_GB' => 'Pants'], $data['names']['web']);
    }

    public function testVariantsWithoutOptionsAreToldApartByName(): void
    {
        $channels = [$this->channel('web', ['de_DE', 'en_US'], null)];
        $product = $this->product(['de_DE' => 'Parfüm', 'en_US' => 'Perfume'], $channels);
        $product->addVariant($this->variant(2, ['de_DE' => '30 ml', 'en_US' => '30 ml']));
        $product->addVariant($this->variant(3, ['de_DE' => '50 ml']));
        $product->removeVariant($product->getVariants()->first());

        [$parent, $first, $second] = array_column($this->formatter($channels, ['de_DE', 'en_US'])->format($product), 'data');

        $this->assertSame(['de_DE' => ['Variante'], 'en_US' => ['Variant']], $parent['variation_attributes']['web']);
        $this->assertSame(['de_DE' => 'Parfüm - 30 ml', 'en_US' => 'Perfume - 30 ml'], $first['names']['web']);
        $this->assertSame(['Variant' => '30 ml'], $first['attributes']['web']['en_US']);
        $this->assertSame(['de_DE' => 'Parfüm - 50 ml', 'en_US' => 'Perfume - 50 ml'], $second['names']['web'], 'the channel\'s default locale names it where a name is missing');
    }

    public function testVariantsWithoutOptionsOrNamesStayAsTheyWere(): void
    {
        $channels = [$this->channel('web', ['en_US'], null)];
        $product = $this->product(['en_US' => 'Perfume'], $channels);
        $product->addVariant($this->variant(2, []));

        [$parent, $first] = array_column($this->formatter($channels, ['en_US'])->format($product), 'data');

        $this->assertSame([], $parent['variation_attributes']['web']['en_US']);
        $this->assertSame('Perfume', $first['names']['web']['en_US']);
        $this->assertEquals(new \stdClass(), $first['attributes']['web']['en_US']);
    }

    public function testASpecNamedByANumberKeepsItsNameOnVariations(): void
    {
        $attribute = new ProductAttribute();
        $attribute->setCode('voltage');
        $attribute->setStorageType('text');
        $attribute->setCurrentLocale('en_US');
        $attribute->setFallbackLocale('en_US');
        $name = new ProductAttributeTranslation();
        $name->setLocale('en_US');
        $name->setName('230');
        $attribute->addTranslation($name);
        $value = new ProductAttributeValue();
        $value->setAttribute($attribute);
        $value->setLocaleCode('en_US');
        $value->setValue('yes');
        $channels = [$this->channel('web', ['en_US'], null)];
        $product = $this->product(['en_US' => 'Lamp'], $channels);
        $product->addAttribute($value);
        $product->addVariant($this->variant(2, []));

        $this->assertSame([230 => 'yes'], $this->formatter($channels, ['en_US'])->format($product)[1]['data']['attributes']['web']['en_US']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'list' => ['<ul><li>Battery 20 h</li><li>5 ATM</li></ul>', "Battery 20 h\n\n5 ATM"];
        yield 'table row' => ['<tr><td>Germany</td><td>4.90</td></tr>', 'Germany  4.90'];
        yield 'line break' => ['one<br>two<br/>three', "one\ntwo\nthree"];
        yield 'inline tags stay glued' => ['<p>H<sub>2</sub>O is <b>wet</b>.</p>', 'H2O is wet.'];
        yield 'entities' => ['<p>Q&amp;A&nbsp;f&uuml;r &lt;5 mm</p>', "Q&A\u{A0}für &lt;5 mm"];
        yield 'plain text is not touched' => [" 5 < 6 &amp; 7\n", " 5 < 6 &amp; 7\n"];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('texts')]
    public function testHtmlBecomesTextWithoutGluingWords(string $html, string $expected): void
    {
        $this->assertSame($expected, PlainText::fromHtml($html));
    }

    private function formatter(array $channels, array $languages, ?Router $router = null, ?RequestContext $default = null): ProductFormatter
    {
        $repository = $this->createStub(ChannelRepositoryInterface::class);
        $repository->method('findAll')->willReturn($channels);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            fn (string $id, array $parameters, ?string $domain, string $locale): string => $locale === 'de_DE' ? 'Variante' : 'Variant',
        );

        return new ProductFormatter(
            $router ?? $this->router('https://shop.example.com'),
            new ChannelMappingResolver($repository),
            $languages,
            defaultContext: $default,
            translator: $translator,
        );
    }

    private function router(string $address): Router
    {
        return new Router(new ClosureLoader(), function (): RouteCollection {
            $routes = new RouteCollection();
            $routes->add('sylius_shop_product_show', new Route('/{_locale}/products/{slug}'));

            return $routes;
        }, [], RequestContext::fromUri($address));
    }

    private function channel(string $code, array $locales, ?string $hostname): Channel
    {
        $channel = new Channel();
        $channel->setCode($code);
        $channel->setHostname($hostname);
        foreach ($locales as $localeCode) {
            $locale = new Locale();
            $locale->setCode($localeCode);
            $channel->addLocale($locale);
            $channel->getDefaultLocale() ?? $channel->setDefaultLocale($locale);
        }

        return $channel;
    }

    private function product(array $names, array $channels): Product
    {
        $product = new Product();
        (new \ReflectionProperty($product, 'id'))->setValue($product, 1);
        $product->setCode('P');
        foreach ($names as $locale => $name) {
            $translation = new ProductTranslation();
            $translation->setLocale($locale);
            $translation->setName($name);
            $translation->setSlug(strtolower($name));
            $product->addTranslation($translation);
        }
        foreach ($channels as $channel) {
            $product->addChannel($channel);
        }
        $product->addVariant($this->variant(1, []));

        return $product;
    }

    private function variant(int $id, array $names): ProductVariant
    {
        $variant = new ProductVariant();
        (new \ReflectionProperty($variant, 'id'))->setValue($variant, $id);
        $variant->setCode('V' . $id);
        foreach ($names as $locale => $name) {
            $translation = new ProductVariantTranslation();
            $translation->setLocale($locale);
            $translation->setName($name);
            $variant->addTranslation($translation);
        }

        return $variant;
    }
}
