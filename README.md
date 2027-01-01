# Emporiqa: AI Chatbot and Help Desk for Sylius

[![Packagist Version](https://img.shields.io/packagist/v/emporiqa/sylius-plugin.svg)](https://packagist.org/packages/emporiqa/sylius-plugin)
[![Packagist Downloads](https://img.shields.io/packagist/dt/emporiqa/sylius-plugin.svg)](https://packagist.org/packages/emporiqa/sylius-plugin)
[![License](https://img.shields.io/packagist/l/emporiqa/sylius-plugin.svg)](LICENSE)
[![PHP Version](https://img.shields.io/badge/php-%3E%3D8.1-8892BF.svg)](composer.json)

Integrates [Sylius](https://sylius.com) with [Emporiqa](https://emporiqa.com?utm_source=github&utm_medium=readme&utm_campaign=sylius_plugin), the AI shop assistant and help desk for online stores. It sells and supports from your catalog in the chat on your shop, in your shop's customer emails and in messaging apps, and your team answers every chat and customer email from one Emporiqa dashboard, where anyone can take over and every team member is included. The plugin provides webhook-based synchronization of products and pages, in-chat cart operations with checkout, an embeddable chat widget, order status lookups, and order completion webhooks.

**Does it work with Sylius's own AI plugins?** Yes, alongside them. Plugins such as Ask AI work for you in the admin; Emporiqa is the AI chatbot your shoppers talk to on the storefront. Emporiqa hosts the AI, so the bundle adds no LLM SDK to your project and there is no AI provider key to set up.

The chat reads your synced catalog and pages: a shopper describes what they need (or uploads a photo), and it returns matching products, answers questions from your own content, and adds to the cart and links to checkout through the plugin's APIs. It answers in 65 languages, whichever the shopper writes in.

Emporiqa also drafts replies to your shop's customer emails: connect your shop's mailbox (Gmail, Google Workspace, Microsoft 365, Outlook.com, IONOS, Strato, OVHcloud or any IMAP mailbox) in your Emporiqa dashboard and it drafts each reply from your catalog and pages, in the customer's language. Order details in drafts, and automatic replies, work on Gmail, Google Workspace and Microsoft (Outlook.com and Microsoft 365). Automatic replies are off until you switch them on. They cover only topics your team has already answered many times without changing the draft, and each waits 10 minutes so anyone can stop it. Every other reply is a draft your team checks and sends from your own address. Emporiqa never refunds, cancels or changes an order. Nothing to set up in Sylius.

The same AI shop assistant answers customers on your shop's WhatsApp, Telegram, Messenger and Instagram: connect your own WhatsApp Business number (through Meta's sign-in, with no separate WhatsApp provider), your Telegram bot, and your Facebook Page with its linked Instagram professional account in your Emporiqa dashboard, and it answers from your catalog and pages, with product cards and reply buttons. Your team takes over any of those conversations in the same dashboard. Nothing to set up in Sylius for it either ([WhatsApp](https://emporiqa.com/whatsapp-chatbot/?utm_source=sylius&utm_medium=readme), [all messaging apps](https://emporiqa.com/messaging-apps/?utm_source=sylius&utm_medium=readme)).

Try it yourself on the [live demo store](https://demo.emporiqa.com), or watch the [product tour](https://emporiqa.com/tour/?utm_source=sylius&utm_medium=readme) with chapters: a shopper's question, the comparison, the cart, order status, and your team taking over.

The chat on the demo store:

![Emporiqa chat on the demo store, answering which headphones are better for long flights, the Sony WH-1000XM5 or the Sennheiser Momentum 4: it picks the Sennheiser for its 60-hour ANC battery, offers to add it to the cart, and shows a comparison table of both with photo, price, brand and battery, above a message box with a photo button and a voice button](docs/images/lead-answer.webp)

## Documentation

Everything beyond this page lives in the full developer documentation at [emporiqa.com/docs/sylius/](https://emporiqa.com/docs/sylius/). It covers the configuration reference, webhook events and payloads, the cart and checkout API, order status, console commands, customization, and troubleshooting.

## Features

- **Product Sync**: Real-time synchronization of Sylius products and variants via webhooks
- **Page Sync**: Synchronization of any translatable page entity (policies, FAQ, blog posts, etc.)
- **Multi-Channel**: Consolidated events with per-channel pricing, availability, and content across all languages
- **Cart & Checkout**: REST API for in-chat cart operations (add, update, remove, clear, view, checkout URL) with event hooks
- **Order Status rule**: Emporiqa's ready-made Order status rule looks orders up through a signed, rate-limited endpoint; a signed-in shopper gives only the number of an order they placed signed in
- **Signed-in customers**: a signed-in shopper sees the price your shop calculates for them, is greeted by first name, and is not asked for a name or email when the chat passes them to your team
- **Other ready-made rules**: under Settings > Rules in Emporiqa, returns, cancellations, order changes, quotes and invoice requests go to your team by email
- **Help desk**: your team answers chats and customer emails in the Emporiqa dashboard, with unlimited team members and no seat fees. Anyone can take over a chat, transfer it, reply with saved replies and hand it back to the AI with a note only the team sees. Labels show why a shopper asked for a person, Mine lists the chats you hold, and New reply marks the ones where the shopper wrote back. Tickets lists what needs a person, chats and customer emails together. If nobody picks up a live request within a few minutes (you choose how many, or switch it off), the chat tells the shopper and answers again, and the request waits for your team's follow-up. The dashboard is in English, German and French, and each person chooses their own language.
- **Customer info**: the plugin tells Emporiqa a signed-in shopper's name, email and newest orders (`actions/customer-info`). Emporiqa uses it to answer "where is my order?" with their newest order when they give no number, and to fill in their email in your rules
- **Orders by email**: when an owner switches on order lookups by email address in Emporiqa, your team sees the orders a customer placed with their email address next to that customer's email (`actions/orders-by-email`), without asking for an order number
- **Order Completion**: Webhook notification when checkout completes (supports both Sylius 1.x and 2.x)
- **Chat Widget**: Cache-safe embeddable chat widget with currency/channel awareness and no inline script (a `script-src` without `'unsafe-inline'` allows it); a signed-in shopper's token comes from an uncached endpoint, never from the page
- **Put the chat on your pages**: a question link, a chat link or a chat page in your page content or product template opens the chat (see [Put the chat on your pages](#put-the-chat-on-your-pages))
- **Visual Search**: Shoppers upload a photo in the widget; the chat matches it against your synced Sylius catalog (no extra config required)
- **Voice Conversations** (optional, off by default): the shopper taps the microphone, speaks, and hears the answer read aloud while the product cards stay on screen. Voice conversations cost extra (see [Pricing](#pricing))
- **Widget Appearance**: up to four starter questions per language under the welcome message, your store's picture in the chat header and next to the chat's answers, and your team's own names and photos on their replies
- **Multi-language**: Syncs content in all configured Sylius locales with currency switcher support. The chat itself answers in 65 languages, independent of which locales you sync. A locale left out of `enabled_languages` is not synced, and its pages show no chat
- **Claude and ChatGPT**: connect Claude, ChatGPT (as a custom connector) or any app that supports MCP connectors to Emporiqa, and it creates your store and sets up the chat. Later it tells you how each store is doing, who is waiting for your team and what customers emailed, and changes your settings; nothing on a live store changes before your yes ([Claude and ChatGPT connector](https://emporiqa.com/claude-chatgpt-connector/?utm_source=sylius&utm_medium=readme), [how to connect it](https://emporiqa.com/docs/ai-assistants/?utm_source=sylius&utm_medium=readme))
- **Console Commands**: Memory-efficient sync commands with batching, dry-run, and session management
- **Webhook Retry**: Automatic retry with backoff for transient failures; changes Emporiqa did not accept (down, a wrong secret) are kept and sent again with a later change
- **Only what the shop shows**: a disabled product, variant or page is removed from Emporiqa, so the chat never links a page your shop answers with 404
- **Extensible**: Decorate any service interface, listen to events (`PostFormatEvent`, `CartOperationEvent`, `CustomerPricesEvent`, `PreSyncEvent`, etc.)

Emporiqa also works with Drupal Commerce, WooCommerce, Magento, PrestaShop, Shopware, and any store via webhook API. One Emporiqa account and dashboard runs across all of them.

## Requirements

- PHP 8.1+ (Sylius 2.3 itself needs PHP 8.3+, and Symfony 8 needs PHP 8.4+)
- Sylius 1.12 or later 1.x, or Sylius 2.0 to 2.3
- Symfony 6.4, 7.x or 8.x (6.0 to 6.3 are not supported). Symfony 8 needs Sylius 2.3, with `extra.symfony.require` set to `^8.0` in your shop's `composer.json`
- An Emporiqa account ([sign up](https://emporiqa.com?utm_source=github&utm_medium=readme&utm_campaign=sylius_plugin))

Checked on Sylius 2.3 with PHP 8.5, and with Symfony 8.2 on PHP 8.4, on Sylius
2.0, 2.1, 2.2, 1.13 and 1.14 with PHP 8.3, and on Sylius 1.12 with PHP 8.1. Sylius 1.12 and 1.13 no longer
get security fixes. Composer 2.9 and later refuses to install or update Sylius
1.12, 1.13 and 1.14, because of open security advisories for them or for
packages they need, unless you tell it to ignore those advisories: upgrade
Sylius first if you can.

## Installation

There is no Sylius admin screen yet: setup is done by your developer in configuration. The plugin adds no database tables, so there are no migrations to run. The steps, each detailed below:

1. `composer require emporiqa/sylius-plugin`
2. Register the bundle in `config/bundles.php`, if Symfony Flex has not added it
3. Import the plugin's routes in `config/routes/emporiqa.yaml`
4. Create `config/packages/emporiqa.yaml`, reading the store id, webhook URL and webhook secret from environment variables
5. Set `EMPORIQA_STORE_ID`, `EMPORIQA_WEBHOOK_URL` and `EMPORIQA_WEBHOOK_SECRET` (from your Emporiqa dashboard) and `SITE_URL` in `.env`
6. Add the chat widget to your shop's pages, then run `bin/console assets:install` and `bin/console cache:clear`
7. Run `bin/console emporiqa:test-connection`, then `bin/console emporiqa:sync:all`
8. Test the chat in your Emporiqa dashboard and press **Go live**

```bash
composer require emporiqa/sylius-plugin
```

### Register the Plugin

Add to `config/bundles.php`:

```php
return [
    // ... other bundles
    Emporiqa\SyliusPlugin\EmporiqaPlugin::class => ['all' => true],
];
```

### Import Routes

Create `config/routes/emporiqa.yaml`:

```yaml
emporiqa:
    resource: '@EmporiqaPlugin/config/routes.yaml'
```

This registers the Order status endpoints, the cart API endpoints, and the customer token endpoint. If you don't need some features, you can disable them individually in configuration.

### Create Configuration

Create `config/packages/emporiqa.yaml`:

```yaml
emporiqa:
    store_id: '%env(EMPORIQA_STORE_ID)%'
    webhook_url: '%env(EMPORIQA_WEBHOOK_URL)%'
    webhook_secret: '%env(EMPORIQA_WEBHOOK_SECRET)%'
```

These three are required. All other settings have sensible defaults. See the [Configuration Reference](https://emporiqa.com/docs/sylius/#configuration) for the full list.

### Environment Variables

Add to your `.env` file:

```env
EMPORIQA_STORE_ID=your_store_id
EMPORIQA_WEBHOOK_URL=https://emporiqa.com/webhooks/sync/
EMPORIQA_WEBHOOK_SECRET=your_secret_key
```

### Add the Chat Widget

Create `templates/emporiqa/widget.html.twig`:

```twig
{{ emporiqa_cart_widget() }}
```

For the chat without cart support, write `{{ emporiqa_widget() }}` instead. Use one of the two, not both.

Then add it to every page of the shop, in a new file `config/packages/emporiqa_widget.yaml`. On Sylius 2.x:

```yaml
sylius_twig_hooks:
    hooks:
        'sylius_shop.base#javascripts':
            emporiqa_widget:
                template: 'emporiqa/widget.html.twig'
                priority: -10 # after the shop's own scripts (0)
```

On Sylius 1.12 to 1.14:

```yaml
sylius_ui:
    events:
        sylius.shop.layout.javascripts:
            blocks:
                emporiqa_widget:
                    template: 'emporiqa/widget.html.twig'
                    priority: -10 # after the shop's own scripts (10)
```

If your shop has its own copy of Sylius's layout, you can print the widget there before `</body>` instead: `templates/bundles/SyliusShopBundle/shared/layout/base.html.twig` on Sylius 2.x, `templates/bundles/SyliusShopBundle/layout.html.twig` on 1.x.

Both print external scripts only, no inline script, so a `script-src` without `'unsafe-inline'` does not block them; the chat itself needs your Emporiqa host allowed too ([troubleshooting](https://emporiqa.com/docs/widget-embedding/#troubleshooting)). Nothing they print depends on who is signed in, so a shared page cache can serve it. Keep script optimisers (Cloudflare Rocket Loader, bundlers that merge scripts) away from these tags: the scripts read their settings from their own tag, and without it signed-in shoppers are treated as guests.

### Install Bundle Assets

```bash
bin/console assets:install
```

This copies the plugin's JavaScript files (`emporiqa-cart.js`, `emporiqa-customer-token.js`) to `public/bundles/emporiqaplugin/js/`.

### Clear Cache

```bash
bin/console cache:clear
```

### Set the Router Default URI

Console commands run without an HTTP request, so the router needs a base URI to generate absolute product links. In `config/packages/framework.yaml`:

```yaml
framework:
    router:
        default_uri: '%env(SITE_URL)%'
```

And in `.env`:

```env
SITE_URL=https://your-store.com
```

If your shop has several channels, each on its own domain, set `default_uri` to the domain of one of them: product links then go to each channel's hostname, with the scheme, port and path of `default_uri`. If your channels share one domain, leave their hostname empty or set it to that domain; all links then use `default_uri`.

Verify the connection with `bin/console emporiqa:test-connection`, then run a first full sync with `bin/console emporiqa:sync:all`. When the sync is done, test the chat in your [Emporiqa dashboard](https://emporiqa.com/platform/) and press **Go live**. New stores start with the chat off, so shoppers see nothing until you do. You can also set it up from Claude or ChatGPT: connect your assistant and it creates your store, sets up the chat and walks you through the install ([emporiqa.com/docs/ai-assistants/](https://emporiqa.com/docs/ai-assistants/)); you install the plugin and press Go live yourself. The [developer documentation](https://emporiqa.com/docs/sylius/) has the widget variants and the rest of the reference.

## Put the chat on your pages

Links and a chat page you put in your pages open your AI shop assistant; a question link sends its question with one click.

A question link (change the question in both places):

```html
<a href="#emporiqa=Is it waterproof?" class="emporiqa-ask">Is it waterproof?</a>
```

A link that opens the chat:

```html
<a href="#emporiqa" class="emporiqa-ask">Chat with us</a>
```

A chat page, where the chat shows inside the page instead of the corner (give it a height, or it is at least 560px tall):

```html
<div class="emporiqa-inline"></div>
```

Where to put it: in a page's content, or in the product template after the add-to-cart form. Create `templates/emporiqa/product_questions.html.twig` with your links, then add it after add to cart.

On Sylius 2.x, in `config/packages/emporiqa.yaml` (or any file in `config/packages/`):

```yaml
sylius_twig_hooks:
    hooks:
        'sylius_shop.product.show.content.info.summary':
            emporiqa_questions:
                template: 'emporiqa/product_questions.html.twig'
                priority: 50 # after add_to_cart (100), before short_description (0)
```

On Sylius 1.x:

```yaml
sylius_ui:
    events:
        sylius.shop.product.show.right_sidebar:
            blocks:
                emporiqa_questions:
                    template: 'emporiqa/product_questions.html.twig'
                    priority: 4 # after variant_selection (10), which holds add to cart
```

Questions are sent straight away once your shop is listed under Site lock in Emporiqa (Settings > Security); otherwise they are filled in for the shopper to send. More options: [emporiqa.com/docs/widget-embedding/#open-from-page](https://emporiqa.com/docs/widget-embedding/#open-from-page).

## Order status

Emporiqa's ready-made **Order status** rule is how the chat answers "where
is my order?" from your Sylius orders.

1. Set `framework.router.default_uri` to your shop's https address (the
   address must be https).
2. Run `bin/console emporiqa:test-connection`. Under Ready-made rules it
   prints your Order status address (`https://your-store.com/emporiqa/api/`)
   and whether the rule is On.
3. In Emporiqa, add the Order status rule (Settings > Rules). It asks for
   this address: paste it there, then click the link Emporiqa emails you to
   confirm it.
4. Try it with one of your recent order numbers and its email, then click
   Go live.

Shoppers who are not signed in prove an order with its number and email. A
signed-in shopper is matched by their Sylius customer id, for the orders
they placed signed in; an order placed as a guest (even with the same
email) still needs its email. When an email is given, the email is the
proof and the customer id is not checked, so a signed-in shopper can also
look up a guest order they placed with another email.

Once the order is proved, the chat can answer its status and tracking, and
its details when the shopper asks: what was ordered, the totals, payment,
shipping method and delivery time, and the shipping and billing addresses.

The other ready-made rules under Settings > Rules in Emporiqa pass returns,
cancellations, order changes, quotes and invoice requests to your team by
email, with no plugin endpoint involved.

To change that answer or add your own details, listen to
`OrderStatusEvent` (`emporiqa.order_status`). It runs after the answer is
filled. Put your own fields under `extra` (at most 3 levels deep, 30 keys,
strings up to 500 characters):

```php
use Emporiqa\SyliusPlugin\Event\OrderStatusEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: OrderStatusEvent::NAME)]
final class GiftWrapOrderStatusListener
{
    public function __invoke(OrderStatusEvent $event): void
    {
        $data = $event->getData();
        $data['extra']['gift_wrap'] = true;
        $event->setData($data);
    }
}
```

The same address also answers `actions/customer-prices`, which gives
Emporiqa the prices a signed-in customer pays. In Sylius core that is the
channel price with its catalog promotions, the same as the synced price.

To change that answer, or to give a customer no prices, listen to
`CustomerPricesEvent` (`emporiqa.customer_prices`). A product without an
entry falls back to the synced price, so a shop that hides prices also takes
them out of the sync with `PostFormatEvent`:

```php
use Emporiqa\SyliusPlugin\Event\CustomerPricesEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: CustomerPricesEvent::NAME)]
final class ApprovedCustomersOnlyListener
{
    public function __invoke(CustomerPricesEvent $event): void
    {
        if ($event->getCustomer()->getGroup()?->getCode() !== 'wholesale') {
            $event->hidePrices();
        }
    }
}
```

### Customer info

The same address answers `actions/customer-info`: for a signed-in shopper
(matched by their Sylius customer id from a token Emporiqa verified), the
account's name, first and last name and email, and up to 10 of the
orders they placed signed in, newest first: number, date, status, total
and currency. Carts, guest checkouts (also those with the account's email,
which Sylius keeps on the same customer record), and orders in channels
the plugin does not sync are left out. Nothing else is sent: no
addresses, phone or internal ids. There is nothing to set up.

To remove fields or add your own, listen to `CustomerInfoEvent`
(`emporiqa.customer_info`). It runs after the answer is filled; `extra`
takes the same bounds as for Order status:

```php
use Emporiqa\SyliusPlugin\Event\CustomerInfoEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: CustomerInfoEvent::NAME)]
final class LoyaltyCustomerInfoListener
{
    public function __invoke(CustomerInfoEvent $event): void
    {
        $data = $event->getData();
        unset($data['customer']['email']);
        $data['extra']['loyalty_tier'] = 'gold';
        $event->setData($data);
    }
}
```

Customer info is limited to 30 calls per customer and 600 per store per
10 minutes.

### Orders by email

The same address answers `actions/orders-by-email`, for your team in
Emporiqa only, once an owner switches on order lookups by email address
there: given a customer's email address, up to 10 orders placed with it in
the last two years, newest first: number, date, status, total and
currency. These are exactly the orders Order status opens with that email:
the email of the order's customer, equal case aside (never a partial
match, and `%` or `_` in an address are plain characters), guest and
account orders alike, never a cart, and only in the channels the plugin
syncs. Nothing else is sent: no names, addresses, ids or the email itself.
There is nothing to set up. It is limited to 10 lookups per email address
and 300 per store per 10 minutes, counted apart from Order status.

The rate limits of these endpoints are counted in `cache.app`. If your shop
runs on more than one web server, that pool must be shared (Redis or
Memcached), not APCu.

## The chat tells shoppers it is an AI

The default greeting says the shopper is talking to the store's AI assistant, in
every language the chat speaks. A merchant who rewrites that greeting has to keep
the disclosure: one that drops it is refused when saved. Emporiqa's
[Terms of Service](https://emporiqa.com/terms-of-service/) section 8.6 treats
removing it, including through custom CSS or custom code, as a breach.

## Keeping your catalog in sync

Product and variant changes made in the Sylius admin, price and stock changes, and page changes reach Emporiqa automatically, including a variant added or deleted in the admin and a page edited in one language only. Products created, deleted or otherwise changed through Sylius's admin API or an import are not sent until the next full sync: if an ERP, a PIM or a script feeds your catalog, run `bin/console emporiqa:sync:all` after each import or every night. Delivery is synchronous: events queue per request and flush on `kernel.terminate`, so no `messenger:consume` worker, supervisord setup, or background cron is required. If Emporiqa does not accept a batch (it is down, or the secret is wrong after a change), the changed products and pages are noted in `cache.app` and sent again later, built again from your shop at that moment, so a retry never sends an older version than one Emporiqa already has. A retry rides on a later change that Emporiqa accepted, in a request where no shopper is signed in (an admin's save, a guest's order): that change goes first, then at most 25 waiting items, oldest first, each tried at most once every 10 minutes. Up to 500 items wait, for at most 7 days and 20 tries each (spaced by those 10 minutes, so hours of outage); `bin/console emporiqa:test-connection` says how many are waiting, and a completed `emporiqa:sync:all` makes them unnecessary. With `symfony/lock` installed, the list is updated under a lock. A retried deletion of an item that is gone dispatches `PreSyncEvent` with operation `delete` and an `Emporiqa\SyliusPlugin\Model\DeletedItem` as the entity, so a listener that cancels deletions is honoured. Re-run `bin/console emporiqa:sync:all` after changes that do not re-save products (a new channel, locale or currency, a moved taxon, a changed tax rate or promotion, a renamed brand attribute, products created, changed or deleted through the admin API or an import, or an extended outage on the Emporiqa side), and once a week as a safety net. The commands and their flags are documented in [Console Commands](https://emporiqa.com/docs/sylius/#console-commands).

`PostFormatEvent` fires whenever a product or page is formatted: on save, on retry, in the full sync and in `emporiqa:test-connection`. Check `getEntity()` to tell a product from a page. Stock-only changes send just availability and stock and do not go through it.

## Remove the plugin

Keep to this order: with `composer remove` first, a production shop shows an error page.

1. Delete `config/packages/emporiqa_widget.yaml`, `config/packages/emporiqa.yaml`, `config/routes/emporiqa.yaml` and `templates/emporiqa/`, and take out any other place where your own templates or code use the plugin (`emporiqa_cart_widget()`, `emporiqa_widget()`, event listeners).
2. Delete the `EmporiqaPlugin` line in `config/bundles.php`.
3. Run `bin/console cache:clear`.
4. Run `composer remove emporiqa/sylius-plugin`, then delete the `EMPORIQA_*` lines in `.env`.

If the shop already shows an error page because the package went first, do steps 1 and 2, delete `var/cache/prod` and run `bin/console cache:clear`.

## Pricing

The plugin is free. Emporiqa is a paid service: you pay per conversation, with no monthly fee, and every store starts with signup credit, no card needed. The help desk and every team member are included, with no seat fees. Pricing: [emporiqa.com/pricing/](https://emporiqa.com/pricing/?utm_source=sylius&utm_medium=readme)

## Support

- **Integration overview**: [https://emporiqa.com/integrations/sylius/](https://emporiqa.com/integrations/sylius/)
- **Documentation**: [https://emporiqa.com/docs/sylius/](https://emporiqa.com/docs/sylius/)
- **Issues**: [https://github.com/emporiqa/sylius/issues](https://github.com/emporiqa/sylius/issues)
- **Email**: [support@emporiqa.com](mailto:support@emporiqa.com)

## License

MIT License - see [LICENSE](LICENSE) file for details.

## Who makes Emporiqa

Emporiqa is built and run by [Rosel Group LTD](https://emporiqa.com/about/), an EU software company in Sofia, Bulgaria, founded by [Rosen Hristov](https://www.linkedin.com/in/rosen-hristov/), a former agency CTO who has built e-commerce software for 15 years. We work with every store ourselves, before and after the sale. It is GDPR-compliant and never uses shopper data to train AI models. This plugin is listed on [Sylius Addons](https://addons.sylius.com/en_US/products/emporiqa), which reviews every submission before it goes on the shelf, and it installs from Packagist with Composer.
