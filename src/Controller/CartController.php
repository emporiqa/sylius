<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Emporiqa\SyliusPlugin\Event\CartOperationEvent;
use Emporiqa\SyliusPlugin\Service\CurrencyHelper;
use Emporiqa\SyliusPlugin\Service\OrderStatusLookup;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Core\Repository\ProductVariantRepositoryInterface;
use Sylius\Component\Currency\Context\CurrencyContextInterface;
use Sylius\Component\Currency\Context\CurrencyNotFoundException;
use Sylius\Component\Currency\Converter\CurrencyConverterInterface;
use Sylius\Component\Inventory\Checker\AvailabilityCheckerInterface;
use Sylius\Component\Order\Context\CartContextInterface;
use Sylius\Component\Order\Context\CartNotFoundException;
use Sylius\Component\Order\Modifier\OrderItemQuantityModifierInterface;
use Sylius\Component\Order\Modifier\OrderModifierInterface;
use Sylius\Component\Order\Processor\OrderProcessorInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class CartController
{
    public function __construct(
        private CartContextInterface $cartContext,
        private OrderModifierInterface $orderModifier,
        private OrderItemQuantityModifierInterface $orderItemQuantityModifier,
        private FactoryInterface $orderItemFactory,
        private ProductVariantRepositoryInterface $variantRepository,
        private EntityManagerInterface $entityManager,
        private RouterInterface $router,
        private ?LoggerInterface $logger = null,
        private ?CsrfTokenManagerInterface $csrfTokenManager = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private bool $enabled = true,
        private string $mediaBasePath = '/media/image/',
        private ?AvailabilityCheckerInterface $availabilityChecker = null,
        private int $quantityLimit = 9999,
        private ?OrderProcessorInterface $orderProcessor = null,
        private ?CurrencyContextInterface $currencyContext = null,
        private ?CurrencyConverterInterface $currencyConverter = null,
    ) {}

    private function guardEnabled(): ?JsonResponse
    {
        if (!$this->enabled) {
            return new JsonResponse(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return null;
    }

    public function getCsrfToken(): JsonResponse
    {
        if ($notFound = $this->guardEnabled()) {
            return $notFound;
        }

        if (!$this->csrfTokenManager) {
            return new JsonResponse(['token' => '']);
        }

        $token = $this->csrfTokenManager->getToken('emporiqa_cart')->getValue();
        $response = new JsonResponse(['token' => $token]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function getCart(Request $request): JsonResponse
    {
        if ($notFound = $this->guardEnabled()) {
            return $notFound;
        }

        try {
            $cart = $this->cartContext->getCart();
        } catch (CartNotFoundException) {
            return new JsonResponse([
                'success' => true,
                'checkoutUrl' => null,
                'cart' => $this->emptyCart(),
            ]);
        }

        $locale = $this->getRequestLocale($request);

        /** @var OrderInterface $cart */
        return new JsonResponse([
            'success' => true,
            'checkoutUrl' => $this->buildCheckoutUrl($cart, $locale),
            'cart' => $this->formatCart($cart, $locale),
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        if ($notFound = $this->guardEnabled()) {
            return $notFound;
        }

        if ($error = $this->validateCsrf($request)) {
            return $error;
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return new JsonResponse(['success' => false, 'error' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        $items = $body['items'] ?? [];
        if (empty($items)) {
            return new JsonResponse(['success' => false, 'error' => 'No items provided'], Response::HTTP_BAD_REQUEST);
        }

        if ($cancelResponse = $this->dispatchCartOperation('add', $body)) {
            return $cancelResponse;
        }

        try {
            /** @var OrderInterface $cart */
            $cart = $this->cartContext->getCart();
        } catch (CartNotFoundException) {
            return new JsonResponse(['success' => false, 'error' => 'No active cart session'], Response::HTTP_BAD_REQUEST);
        }

        try {
            // Every item is checked before the cart is changed, so a refused
            // item never leaves the ones before it half added.
            $lines = [];
            $added = [];
            foreach ($items as $item) {
                $rawId = $item['variation_id'] ?? null;
                if (!$rawId) {
                    return new JsonResponse(
                        ['success' => false, 'error' => 'Missing variation_id'],
                        Response::HTTP_BAD_REQUEST,
                    );
                }

                $variant = $this->resolveVariant($rawId, true);
                if (!$variant || !$this->isSellableInCart($variant, $cart)) {
                    return new JsonResponse(
                        ['success' => false, 'error' => 'Variant ' . $rawId . ' not found'],
                        Response::HTTP_NOT_FOUND,
                    );
                }

                $quantity = max(1, (int) ($item['quantity'] ?? 1));
                $variantId = (int) $variant->getId();
                $added[$variantId] = ($added[$variantId] ?? 0) + $quantity;
                $inCart = $this->findOrderItemByVariant($cart, $variantId)?->getQuantity() ?? 0;
                if ($error = $this->quantityError($variant, $quantity, $inCart + $added[$variantId])) {
                    return $error;
                }

                $lines[] = [$variant, $quantity];
            }

            foreach ($lines as [$variant, $quantity]) {
                $existingItem = $this->findOrderItemByVariant($cart, (int) $variant->getId());

                if ($existingItem) {
                    $newQty = $existingItem->getQuantity() + $quantity;
                    $this->orderItemQuantityModifier->modify($existingItem, $newQty);
                    $this->orderProcessor?->process($cart);
                } else {
                    /** @var OrderItemInterface $orderItem */
                    $orderItem = $this->orderItemFactory->createNew();
                    $orderItem->setVariant($variant);
                    $this->orderItemQuantityModifier->modify($orderItem, $quantity);
                    $this->orderModifier->addToOrder($cart, $orderItem);
                }
            }

            $this->entityManager->persist($cart);
            $this->entityManager->flush();

            $locale = $this->getRequestLocale($request);

            return new JsonResponse([
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($cart, $locale),
                'cart' => $this->formatCart($cart, $locale),
            ]);
        } catch (\Exception $e) {
            $this->logger?->error('Cart add failed', ['exception_class' => $e::class]);
            return new JsonResponse(['success' => false, 'error' => 'Failed to add item to cart'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function update(Request $request): JsonResponse
    {
        if ($notFound = $this->guardEnabled()) {
            return $notFound;
        }

        if ($error = $this->validateCsrf($request)) {
            return $error;
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return new JsonResponse(['success' => false, 'error' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        $rawId = $body['variation_id'] ?? null;
        $quantity = $body['quantity'] ?? null;

        if (!$rawId || $quantity === null) {
            return new JsonResponse(['success' => false, 'error' => 'Missing variation_id or quantity'], Response::HTTP_BAD_REQUEST);
        }

        if ($cancelResponse = $this->dispatchCartOperation('update', $body)) {
            return $cancelResponse;
        }

        try {
            /** @var OrderInterface $cart */
            $cart = $this->cartContext->getCart();
        } catch (CartNotFoundException) {
            return new JsonResponse(['success' => false, 'error' => 'Cart is empty'], Response::HTTP_NOT_FOUND);
        }

        try {
            $variant = $this->resolveVariant($rawId);
            $orderItem = $variant ? $this->findOrderItemByVariant($cart, (int) $variant->getId()) : null;
            if (!$orderItem) {
                return new JsonResponse(['success' => false, 'error' => 'Item not found in cart'], Response::HTTP_NOT_FOUND);
            }

            $newQty = max(1, (int) $quantity);
            if (!$this->isSellableInCart($variant, $cart)) {
                return new JsonResponse(['success' => false, 'error' => 'Variant ' . $rawId . ' not found'], Response::HTTP_NOT_FOUND);
            }
            // Lowering a line is always allowed, even below the stock now left.
            $stockToCheck = $newQty > $orderItem->getQuantity() ? $newQty : 0;
            if ($error = $this->quantityError($variant, $newQty, $stockToCheck)) {
                return $error;
            }

            $this->orderItemQuantityModifier->modify($orderItem, $newQty);
            $this->orderProcessor?->process($cart);
            $this->entityManager->persist($cart);
            $this->entityManager->flush();

            $locale = $this->getRequestLocale($request);

            return new JsonResponse([
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($cart, $locale),
                'cart' => $this->formatCart($cart, $locale),
            ]);
        } catch (\Exception $e) {
            $this->logger?->error('Cart update failed', ['exception_class' => $e::class]);
            return new JsonResponse(['success' => false, 'error' => 'Failed to update cart'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function remove(Request $request): JsonResponse
    {
        if ($notFound = $this->guardEnabled()) {
            return $notFound;
        }

        if ($error = $this->validateCsrf($request)) {
            return $error;
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return new JsonResponse(['success' => false, 'error' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        $rawId = $body['variation_id'] ?? null;
        if (!$rawId) {
            return new JsonResponse(['success' => false, 'error' => 'Missing variation_id'], Response::HTTP_BAD_REQUEST);
        }

        if ($cancelResponse = $this->dispatchCartOperation('remove', $body)) {
            return $cancelResponse;
        }

        try {
            /** @var OrderInterface $cart */
            $cart = $this->cartContext->getCart();
        } catch (CartNotFoundException) {
            return new JsonResponse(['success' => false, 'error' => 'Cart is empty'], Response::HTTP_NOT_FOUND);
        }

        try {
            $variant = $this->resolveVariant($rawId);
            $orderItem = $variant ? $this->findOrderItemByVariant($cart, (int) $variant->getId()) : null;
            if (!$orderItem) {
                return new JsonResponse(['success' => false, 'error' => 'Item not found in cart'], Response::HTTP_NOT_FOUND);
            }

            $this->orderModifier->removeFromOrder($cart, $orderItem);
            $this->entityManager->persist($cart);
            $this->entityManager->flush();

            $locale = $this->getRequestLocale($request);

            return new JsonResponse([
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($cart, $locale),
                'cart' => $this->formatCart($cart, $locale),
            ]);
        } catch (\Exception $e) {
            $this->logger?->error('Cart remove failed', ['exception_class' => $e::class]);
            return new JsonResponse(['success' => false, 'error' => 'Failed to remove item'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function clear(Request $request): JsonResponse
    {
        if ($notFound = $this->guardEnabled()) {
            return $notFound;
        }

        if ($error = $this->validateCsrf($request)) {
            return $error;
        }

        if ($cancelResponse = $this->dispatchCartOperation('clear', [])) {
            return $cancelResponse;
        }

        try {
            /** @var OrderInterface $cart */
            $cart = $this->cartContext->getCart();
        } catch (CartNotFoundException) {
            return new JsonResponse([
                'success' => true,
                'checkoutUrl' => null,
                'cart' => $this->emptyCart(),
            ]);
        }

        try {
            foreach ($cart->getItems()->toArray() as $item) {
                $this->orderModifier->removeFromOrder($cart, $item);
            }
            $this->entityManager->persist($cart);
            $this->entityManager->flush();

            return new JsonResponse([
                'success' => true,
                'checkoutUrl' => null,
                'cart' => $this->emptyCart(),
            ]);
        } catch (\Exception $e) {
            $this->logger?->error('Cart clear failed', ['exception_class' => $e::class]);
            return new JsonResponse(['success' => false, 'error' => 'Failed to clear cart'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function checkoutUrl(Request $request): JsonResponse
    {
        if ($notFound = $this->guardEnabled()) {
            return $notFound;
        }

        try {
            /** @var OrderInterface $cart */
            $cart = $this->cartContext->getCart();
        } catch (CartNotFoundException) {
            return new JsonResponse(['success' => false, 'error' => 'Cart is empty'], Response::HTTP_NOT_FOUND);
        }

        if ($cart->getItems()->isEmpty()) {
            return new JsonResponse(['success' => false, 'error' => 'Cart is empty'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse([
            'success' => true,
            'checkoutUrl' => $this->buildCheckoutUrl($cart, $this->getRequestLocale($request)),
        ]);
    }

    private function validateCsrf(Request $request): ?JsonResponse
    {
        // Fail closed: if the CSRF token manager isn't wired (stripped-down
        // installs, mis-wired DI, tests that forgot to provide it) we must
        // reject the cart operation rather than silently bypass validation.
        // The widget always posts an X-CSRF-Token issued by the host store,
        // so a missing manager indicates a configuration issue and any
        // unsigned cart write should not be honored.
        if (!$this->csrfTokenManager) {
            return new JsonResponse(
                ['success' => false, 'error' => 'CSRF protection unavailable'],
                Response::HTTP_FORBIDDEN,
            );
        }

        $token = $request->headers->get('X-CSRF-Token', '');
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('emporiqa_cart', $token))) {
            return new JsonResponse(
                ['success' => false, 'error' => 'Invalid CSRF token'],
                Response::HTTP_FORBIDDEN,
            );
        }

        return null;
    }

    /**
     * Resolves a variant from various identification_number formats:
     * - "variation-{id}" → variant by Sylius ID
     * - "product-{id}" → first variant of that product (simple products);
     *   the first enabled one when adding
     * - Numeric (e.g. 24) → variant by Sylius ID
     * - Any other string (e.g. SKU "PHONE_RED") → variant by code
     */
    private function resolveVariant(string|int $rawId, bool $enabledOnly = false): ?ProductVariantInterface
    {
        $rawId = (string) $rawId;

        if (preg_match('/^variation-(\d+)$/', $rawId, $matches)) {
            return $this->variantRepository->find((int) $matches[1]);
        }

        if (preg_match('/^product-(\d+)$/', $rawId, $matches)) {
            $criteria = ['product' => (int) $matches[1]];
            if ($enabledOnly) {
                $criteria['enabled'] = true;
            }

            return $this->variantRepository->findOneBy($criteria, ['position' => 'ASC']);
        }

        if (is_numeric($rawId)) {
            return $this->variantRepository->find((int) $rawId);
        }

        return $this->variantRepository->findOneBy(['code' => $rawId]);
    }

    /**
     * What Sylius's own add-to-cart checks before stock: the variant and its
     * product are enabled and the product is sold in the cart's channel. A
     * refused variant answers like a missing one, so the API does not reveal
     * hidden products.
     */
    private function isSellableInCart(ProductVariantInterface $variant, OrderInterface $cart): bool
    {
        $product = $variant->getProduct();
        $channel = $cart->getChannel();

        return $variant->isEnabled()
            && $product !== null
            && $product->isEnabled()
            && $channel !== null
            && $product->hasChannel($channel);
    }

    /**
     * Sylius's quantity range (1 to `sylius.order_item_quantity_modifier.limit`)
     * and its availability checker, which passes untracked variants. Zero for
     * $quantityInCart skips the stock check.
     */
    private function quantityError(ProductVariantInterface $variant, int $quantity, int $quantityInCart): ?JsonResponse
    {
        if ($quantity > $this->quantityLimit) {
            return new JsonResponse(
                ['success' => false, 'error' => 'Quantity must be between 1 and ' . $this->quantityLimit],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($quantityInCart > 0 && $this->availabilityChecker !== null
            && !$this->availabilityChecker->isStockSufficient($variant, $quantityInCart)) {
            return new JsonResponse(
                ['success' => false, 'error' => 'Not enough stock for ' . ($variant->getCode() ?? 'variation-' . $variant->getId())],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return null;
    }

    private function findOrderItemByVariant(OrderInterface $cart, int $variantId): ?OrderItemInterface
    {
        foreach ($cart->getItems() as $orderItem) {
            /** @var OrderItemInterface $orderItem */
            $variant = $orderItem->getVariant();
            if ($variant && $variant->getId() === $variantId) {
                return $orderItem;
            }
        }

        return null;
    }

    /** The amounts and the line names the shop's cart page shows. */
    private function formatCart(OrderInterface $cart, ?string $locale = null): array
    {
        $baseCurrency = $cart->getCurrencyCode() ?? $cart->getChannel()?->getBaseCurrency()?->getCode() ?? '';
        $currencyCode = $this->displayCurrency($baseCurrency);
        $amount = fn (int $value): float => CurrencyHelper::toCurrencyUnits(
            $this->currencyConverter?->convert($value, $baseCurrency, $currencyCode) ?? $value,
            $currencyCode,
        );
        $items = [];
        $itemCount = 0;

        foreach ($cart->getItems() as $orderItem) {
            /** @var OrderItemInterface $orderItem */
            $variant = $orderItem->getVariant();
            $product = $variant?->getProduct();

            $imageUrl = null;
            $productUrl = null;

            if ($variant) {
                $imageUrl = $this->resolveImageUrl($variant);
            }

            if ($product) {
                $productUrl = $this->generateProductUrl($product, $locale);
            }

            $qty = $orderItem->getQuantity();

            $items[] = [
                'product_id' => $product ? 'product-' . $product->getId() : null,
                'variation_id' => $variant ? 'variation-' . $variant->getId() : null,
                'name' => $this->lineName($orderItem, $locale),
                'quantity' => $qty,
                'unit_price' => $amount($orderItem->getDiscountedUnitPrice()),
                'image_url' => $imageUrl,
                'product_url' => $productUrl,
            ];
            $itemCount += $qty;
        }

        return [
            'items' => $items,
            'item_count' => $itemCount,
            'total' => $amount($cart->getTotal()),
            'currency' => $currencyCode,
        ];
    }

    /** Sylius keeps the cart in the channel's base currency and converts it for display. */
    private function displayCurrency(string $baseCurrency): string
    {
        if ($this->currencyConverter === null) {
            return $baseCurrency;
        }

        try {
            return $this->currencyContext?->getCurrencyCode() ?? $baseCurrency;
        } catch (CurrencyNotFoundException) {
            return $baseCurrency;
        }
    }

    /** With the options, or the variant's name, when the product has several variants. */
    private function lineName(OrderItemInterface $orderItem, ?string $locale): string
    {
        $name = $orderItem->getProductName() ?? '';
        $product = $orderItem->getVariant()?->getProduct();
        if ($product === null || (!$product->hasOptions() && $product->getVariants()->count() < 2)) {
            return $name;
        }
        $label = OrderStatusLookup::variantLabel($orderItem, $locale);

        return $label === '' ? $name : $name . ' - ' . $label;
    }

    private function buildCheckoutUrl(OrderInterface $cart, ?string $locale = null): ?string
    {
        if ($cart->getItems()->isEmpty()) {
            return null;
        }

        try {
            $params = [];
            if ($locale) {
                $params['_locale'] = $locale;
            }

            return $this->router->generate(
                'sylius_shop_checkout_start',
                $params,
                UrlGeneratorInterface::ABSOLUTE_URL,
            );
        } catch (\Exception $e) {
            $this->logger?->warning('Failed to generate checkout URL', [
                'cart_id' => $cart->getId(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function resolveImageUrl(ProductVariantInterface $variant): ?string
    {
        foreach ($variant->getImages() as $image) {
            if ($image->getPath()) {
                return $this->generateImageUrl($image->getPath());
            }
        }

        $product = $variant->getProduct();
        if ($product) {
            foreach ($product->getImages() as $image) {
                if ($image->getPath()) {
                    return $this->generateImageUrl($image->getPath());
                }
            }
        }

        return null;
    }

    private function generateProductUrl(object $product, ?string $locale = null): ?string
    {
        try {
            $translation = $locale && method_exists($product, 'getTranslation')
                ? $product->getTranslation($locale)
                : $product->getTranslation();
            $slug = method_exists($translation, 'getSlug') ? $translation->getSlug() : null;
            if (!$slug) {
                return null;
            }

            $params = ['slug' => $slug];
            if ($locale) {
                $params['_locale'] = $locale;
            }

            return $this->router->generate(
                'sylius_shop_product_show',
                $params,
                UrlGeneratorInterface::ABSOLUTE_URL,
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private function generateImageUrl(string $path): string
    {
        $context = $this->router->getContext();
        $scheme = $context->getScheme() ?: 'https';
        $host = $context->getHost();
        $baseUrl = $host ? $scheme . '://' . $host : '';

        $mediaBase = rtrim($this->mediaBasePath, '/');

        return $baseUrl . $mediaBase . '/' . ltrim($path, '/');
    }

    private function dispatchCartOperation(string $operation, array $parameters): ?JsonResponse
    {
        if (!$this->eventDispatcher) {
            return null;
        }

        $event = new CartOperationEvent($operation, $parameters);
        $this->eventDispatcher->dispatch($event, CartOperationEvent::NAME);

        if ($event->isCancelled()) {
            $reason = $event->getCancelReason() ?: 'Operation not allowed';
            return new JsonResponse(
                ['success' => false, 'error' => $reason],
                Response::HTTP_FORBIDDEN,
            );
        }

        return null;
    }

    private function getRequestLocale(Request $request): ?string
    {
        $locale = $request->headers->get('X-Locale', '');

        return $locale !== '' ? $locale : null;
    }

    private function emptyCart(): array
    {
        return ['items' => [], 'item_count' => 0, 'total' => 0.0, 'currency' => ''];
    }
}
