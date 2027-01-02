# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

PagBank for WooCommerce is a WordPress plugin that integrates PagBank payment gateway with WooCommerce, supporting credit card, debit card, Pix, boleto (bank slip), Pay with PagBank and Checkout PagBank, plus Google Pay and Apple Pay behind the `PAGBANK_FEATURE_FLAG_GOOGLE_PAY_ENABLED` / `PAGBANK_FEATURE_FLAG_APPLE_PAY_ENABLED` constants. The plugin is designed for Brazilian e-commerce with marketplace support (Dokan and WCFM) and includes split payment functionality.

## Technology Stack

- **Backend**: PHP with WordPress/WooCommerce; the supported versions are in `plugin.config.json`
- **Frontend**: TypeScript with Vite
- **Package Management**: pnpm for Node.js, Composer for PHP
- **Development Environment**: Docker Compose with WordPress, MariaDB, and PHPMyAdmin

## Development Commands

### Setup
```bash
# Full, idempotent setup: dependencies, Docker stack, build, WordPress, store and PagBank connection
pnpm run setup  # `pnpm setup` is a built-in pnpm command

# Install PHP dependencies
pnpm composer install

# Start Docker environment
docker compose up -d --wait

# Save the PagBank connection of the current site to the main checkout's .env for future setups
pnpm pagbank:save-credentials
```

Access the development site at http://wordpress.localhost (`wordpress` / `wordpress`); the setup installs WordPress under that URL.

**Development Services:**
- WordPress: http://wordpress.localhost
- PHPMyAdmin: http://localhost:8081
- Mailpit (Email testing): http://localhost:8025
- PagBank mock dashboard: http://localhost:8082 (only used after `pnpm pagbank mock`)
- PagBank webhooks: a public `*.trycloudflare.com` URL that changes on every start; `pnpm tunnel:url` prints it

**Worktrees:** those URLs belong to the main checkout. A worktree runs its own stack (Compose project, `wp/`, database volume) on the ports `pnpm worktree:env` reserved in its `.env`: read `WP_URL`, `PHPMYADMIN_PORT`, `MAILPIT_PORT` and `PAGBANK_MOCK_PORT` from there, never assume port 80, and only run `docker compose` from the worktree's own directory so you don't stop or reset another one's stack. `pnpm run setup` writes the `.env` itself; run `pnpm worktree:env` before `docker compose up` if you start the stack first.

A worktree's stack never starts on its own (Orca's `setup` hook, `scripts/worktree-setup.sh`, only installs the dependencies, reserves the ports and builds the CodeGraph index). Start it only when the task needs WordPress: `pnpm run setup` the first time, which ends with `Setup complete: <url>`, and `docker compose up -d --wait` after that. Run `docker compose stop` when you are done, so stacks don't pile up. Unit tests, linting and builds need no stack. PHP notices and errors land in `logs/debug.log`, and e-mails in Mailpit.

The WordPress image's entrypoint remaps `www-data` to the UID/GID of the checkout's owner and hands it whatever an older stack left in `wp/` and `logs/` as `www-data` (33) or `root`, so both stay writable and deletable from the host. Keep it that way: run WP-CLI as `www-data`, mount only `logs/` (never all of `/var/log`, where Apache's root master writes) and don't create host folders from a root container. To delete a worktree, run `scripts/worktree-remove.sh` first (stack down, volume dropped, `wp/` and `logs/` removed); Orca's `archive` hook in `orca.yaml` already does, but `orca worktree rm` only runs it with `--run-hooks`, and only when the main checkout's `orca.yaml` has it.

### Build & Development
```bash
# Build production bundle (runs composer install --no-dev first)
pnpm build

# Development mode with watch
pnpm dev

# TypeScript compilation only
tsc

# Production zip into build/, verified by scripts/verify-export.ts
pnpm export
```

### Versioning & Translations
```bash
# Set a new version in every declaration and open its changelog entry
pnpm bump <major|minor|patch|X.Y.Z>

# After editing plugin.config.json: write its versions in every file that repeats them
pnpm sync:metadata

# Check that those files match package.json and plugin.config.json, and the changelog files
pnpm check:version

# Generate languages/pagbank-for-woocommerce.pot, references without line numbers (needs a production build in dist/)
pnpm make:pot

# Regenerate the .pot, merge it into the pt_BR .po, compile it, then check it
pnpm make:translations

# Compile the pt_BR .po into its .mo and script JSON files (pnpm build, dev and export run it)
pnpm compile:translations

# Check that the pt_BR .po translates every string of the .pot and places it in the right files
pnpm check:translations
```

Source strings are in English. `languages/` bundles a complete pt_BR translation, loaded by
`load_plugin_textdomain()` on `init`. Only its `.po` is committed: the `.pot` (`make:pot`), the
`.mo` and the JSON per script (named after the md5 of its `dist/` path) are gitignored and
generated, the last two by `scripts/compile-translations.ts`, which reproduces the output of
`wp i18n make-mo` and `make-json` without PHP. The `#:` references of the `.po` decide which JSON
file gets each string, so they must follow the code. WordPress still prefers a translate.wordpress.org
language pack in `WP_LANG_DIR`, for the scripts too, as long as `wp_set_script_translations()` gets no path: passing the plugin's
`languages/` there would make the bundled JSON win over the pack.

### Linting
```bash
# Lint both PHP and TypeScript
pnpm lint

# Lint PHP only (uses Docker)
pnpm lint:core

# Fix PHP code style issues
pnpm lint:fix:core

# Lint TypeScript/JavaScript only (Biome)
pnpm lint:ui

# Static analysis (PHPStan, baseline in phpstan-baseline.neon)
pnpm analyse
```

### Testing
```bash
# Run PHP unit tests (uses Docker)
pnpm test

# Run specific test
./scripts/phpunit.sh path/to/test.php

# Test the PagBank mock and the capture scenarios, and the scripts (no Docker)
pnpm test:mock
pnpm test:scripts

# Playwright, on a running stack in mock mode; test:e2e:package uses the zip in build/
pnpm pagbank mock && pnpm test:e2e

# Take the WordPress.org screenshots again, on the same stack, after a screen changes
pnpm screenshots
```

### Mocked PagBank API
```bash
# Choose what the site talks to: the mock, or the real API
pnpm pagbank <mock|sandbox|status>

# Run the capture scenarios on the mock; --sandbox calls the real API, so only when asked to
pnpm pagbank:capture [scenario...] [--sandbox]
```

- `dev/pagbank-mock/` is a Hono + Zod server run by Node's type stripping (no build): the API, the OAuth and hosted checkout pages, webhooks, a dashboard and a control API under `/__mock/`
- `dev/mu-plugins/pagbank-mock.php` diverts every PagBank host to it, including the browser SDK's 3DS calls, and fails closed: in mock mode nothing reaches PagBank. `src/` knows nothing about it, and must stay that way; `scripts/verify-export.ts` rejects a zip that contains or mentions the mock
- `scripts/pagbank-mode.php` keeps one set of connection options per mode, so tokens never cross
- When the plugin starts using another PagBank endpoint or field, add it to the mock and to `capture/scenarios.ts`, and record in `dev/pagbank-mock/src/contract.ts` whether the answer comes from the `sandbox`, the `docs`, what the `plugin` requires, or is `assumed`
- PagBank's webhook signature (`x-payload-signature`) does not work with Connect, so the plugin confirms every webhook by querying the API, and the mock does not sign them

### Third-party checkout fields
```bash
# Activate one of the supported field plugins with every field on, or none
pnpm checkout-fields <linknacional|brazilian-market|off>
```

### WooCommerce Subscriptions
```bash
# Turn it on, seeding its products, or off. Needs a copy in the main checkout's private-plugins/
pnpm subscriptions <on|off>
```

`private-plugins/` holds paid plugins, as zips or folders. It is gitignored and must stay so: this repository is public. CI gets WooCommerce Subscriptions from a private repository, in the `subscriptions` job of `e2e.yml`, which must not upload artifacts.

### WordPress CLI
```bash
# Execute WP-CLI commands
pnpm wp <command>

# Activate one marketplace (deactivating the other) and seed vendors/products; `off` disables both.
# Logins, account ids, prices and expected splits: README "Marketplace testing"
pnpm marketplace <dokan|wcfm|off>
```

## Architecture

### Directory Structure

```
src/
├── core/                          # PHP backend code
│   ├── Gateways/                  # One class per payment method, shared traits in Traits/
│   ├── Presentation/              # WP hooks, REST/AJAX handlers, checkout fields, API client
│   │   ├── PaymentGateways.php    # Gateway registration and shared script enqueues
│   │   ├── Connect.php            # PagBank OAuth connection
│   │   ├── Api.php                # PagBank API client
│   │   ├── ApiHelpers.php         # Order → API payload builders
│   │   ├── WebhookHandler.php
│   │   ├── WebhookTest.php        # Test of whether the hosting blocks the webhooks
│   │   ├── PendingOrderCheck.php  # Asks PagBank about the unpaid orders
│   │   ├── CacheControl.php       # Keeps the REST and wc-api answers of the plugin out of page caches
│   │   ├── ChargeRefund.php       # Refunds of an order, with background retries
│   │   ├── OrderPaymentPanel.php  # "PagBank" panel of the order screen, from PaymentDetails and SellerFeeQuote
│   │   ├── PaidOrderStatus.php    # Status of the order after the payment, chosen by the store
│   │   ├── OrderErrorAlerts.php   # Order notes and admin alerts for refused payments
│   │   ├── OrderPayFields.php     # Missing customer data on "Pay for order"
│   │   ├── SubscriptionAddresses.php # Our fields when My Account changes the address of a subscription
│   │   ├── GatewayAccess.php      # Who can use each method
│   │   ├── GeneralSettings.php    # "PagBank" tab of the WooCommerce settings
│   │   ├── CheckoutFieldsSettings.php
│   │   ├── ExtraCheckoutFields.php # Optional fields: IE, IM, RG, date of birth, gender
│   │   ├── LegacyCheckoutFields.php
│   │   ├── PostcodeLookup.php     # Address by postal code: ViaCEP, then BrasilAPI
│   │   └── Blocks/                # Checkout Blocks payment methods and fields
│   ├── Validators/                # CPF, CNPJ, alphanumeric CNPJ and state registration (IE)
│   └── Marketplace/               # PagBank split for Dokan and WCFM
├── templates/                     # PHP templates for checkout, orders and e-mails
└── ui/                            # TypeScript/React frontend code
    ├── entries/                   # One Vite entry per enqueued script (admin/, public/blocks, public/legacy, ...)
    ├── shared/                    # Code shared between entries
    └── styles/                    # SCSS, compiled one file per stylesheet; _partials are only @use'd
```

### Key Architecture Patterns

1. **Payment Gateway Structure**: Each payment method is a class in `src/core/Gateways/` extending `WC_Payment_Gateway_CC` or `WC_Payment_Gateway`, registered in `PaymentGateways::add_gateways()`:
   - `CreditCardPaymentGateway`: Supports tokenization, installments, recurring payments
   - `DebitCardPaymentGateway`: Extends the credit card gateway, with 3DS authentication
   - `GooglePayPaymentGateway`, `ApplePayPaymentGateway`: Wallet payments, Blocks checkout only and on WooCommerce 10.6 or newer, which their official button needs (`Wallets`)
   - `PixPaymentGateway`: Generates QR codes for instant payment
   - `BoletoPaymentGateway`: Generates bank slips
   - `PayWithPagBankGateway`, `CheckoutPaymentGateway`: redirect to PagBank

2. **Singleton Pattern**: Presentation layer classes use `get_instance()` static method for initialization

3. **API Integration**: `Api.php` handles all PagBank API communication with OAuth2 token management
   - `Connect::get_data()` refreshes the token in its last 30 days (on demand and from the daily `pagbank_woocommerce_connect_health_check` cron), under a lock because PagBank invalidates a refresh token once used. It never throws; an expired token returns null, which makes every gateway unavailable
   - `ConnectHealth` records refresh failures per environment (`woocommerce_pagbank_connect_health_{env}`), classified as transient (network, 408/429, 5xx; retried after 15 min) or definitive (other 4xx, `invalid_grant`; retried daily), and emails the merchant once per incident level (temporary failure, renewal refused, connection expired) plus an admin notice and a Connect UI warning. `Connect::save()` (reconnect or successful refresh) clears it. The expiry falls between two daily attempts, so `Connect::get_data()` sends that e-mail from whichever request or cron notices it, under the refresh lock. The e-mail and the notice only cover environments in use: production when any gateway is configured for it, even disabled (renewals and refunds), sandbox when an enabled one is. The others are still refreshed
   - `OrderErrorAlerts::handle_order_error()` handles every failed `create_order`/`create_checkout`: a private order note with the PagBank error, a field-specific customer message when the customer can fix it (CPF/CNPJ, e-mail, phone, name, address), and, for errors only the admin can fix (`pix_key_not_found`/40010, split receivers, HTTP 401/403), a generic "choose another payment method" for the customer plus an alert in `woocommerce_pagbank_order_error_alerts` (keyed `{env}:{key}`) that emails the merchant at most daily and shows a dismissible notice. A successful order of the same gateway clears it (any gateway for 401), and alerts lapse after 7 days without occurrences
   - `OrderErrorAlerts::handle_declined_charge()` handles every DECLINED card/wallet charge, at checkout, renewal and webhook: the `DeclineReasons` order note once per charge (`_pagbank_decline_note_charge_id`) and, when `DeclineReasons::requires_merchant_action()`, the `merchant_decline` alert. A created order does not clear that one, since declines come back on created orders: `resolve()` needs a `PAID`/`AUTHORIZED` charge of the same gateway
   - `ErrorExplanations` turns PagBank's documented error codes, and the answers seen in production, into what went wrong and what to do, for the order notes and the refund alert. It returns an empty string for an unknown error, and the raw PagBank error always follows the explanation. A 403 without `error_messages` is PagBank's firewall (`KEY_BLOCKED`), not a missing permission. A refused refund is also kept in an order note
   - `ChargeRefund::refund()` makes every refund of an order (`CardCheck` refunds the R$ 1 of a card added in My Account, which belongs to none). PagBank refuses to refund a charge in its first minute and burns the `x-idempotency-key` of any answered refund, so the key carries a per-order attempt number (`_pagbank_refund_attempt`) that only moves on after an answer; without one (timeout, 5xx) the key stays, and `40005` makes it read the charge to learn whether the earlier refund went through. The refunds the plugin owes by itself (3DS not authenticated, card check of a free subscription) are retried with Action Scheduler for about seven hours, then left to the merchant in an order note and an e-mail, once per charge
   - `MerchantEmail::send()` sends every e-mail of the plugin to the merchant: through the WooCommerce mailer and its template, to whoever receives the "New order" e-mail (Cc and Bcc included, even when it is disabled, `admin_email` as fallback), as plain text when that e-mail is, and in the store's language, since the Blocks checkout runs in the customer's (`_locale=user`). Never call `wp_mail()` directly

   - `PaymentDetails` keeps what PagBank answered about the last charge of an order (`_pagbank_payment_details`), declined ones included, and every path that creates or updates a charge calls `record()`. It is bound to the order id, since WooCommerce Subscriptions and Dokan copy order meta. No BIN, holder or token may enter it
   - `SellerFeeQuote` asks `/charges/fees/calculate` with `show_seller_fees` in the background after each payment, because no charge tells the fee of the store. Debit cards and the sandbox have no quote. `OrderPaymentPanel` only reads the order, never the API: what is unknown has no row, and the estimated net (charged − interest of the customer − fee) is left out of refunded and split payments

4. **Webhook Processing**: `WebhookHandler.php` processes payment status updates from PagBank
   - Logs: the message alone must say which order it is about and what was done, since WooCommerce collapses the context; an expected skip says so. `error` is for what the store or PagBank has to solve, `warning` for what was refused, `info` for what was done and `debug` for the steps. A new outcome of `apply_charge()` needs its words in `describe_outcome()`
   - `LogPrivacy` hides the customer's personal data (name, document, e-mail, phone, address) and the secrets of the order in the entries of the API and of the webhooks; a new field with personal data must be added to it. `PAGBANK_SAFE_REQUEST_LOG` set to `false` in `wp-config.php` logs them in full, except the card data
   - Never assume that a paid order is `processing` or `completed`: `PaidOrderStatus` lets the store choose another status, including one of another plugin, which then counts in `$order->is_paid()`. It only replaces `processing`, so orders with nothing to fulfil are still completed by WooCommerce. A `PAID` webhook of a charge other than the stored `_pagbank_charge_id` goes through `apply_other_charge()`, verified through its own PagBank order when another one is stored: it completes an unpaid order when the amount and the 3DS outcome fit, and in the other cases it only tells the merchant, once per charge, in an order note and an e-mail: an order already paid by another charge, another amount, or an order that now has a method that is not from PagBank
   - Checkout PagBank and Pay with PagBank store no charge before the payment, so this is their normal path. `forget_current_charge()` records how much a filter made the request differ from the order total (`_pagbank_page_amount_difference`); an order without that meta comes from an older version and is not held to the amount. The interest of their installments may only show in the amount
   - An order may be paid by an earlier charge while the checkout waits for PagBank. Pix, boleto and the redirect gateways then drop the new code or link (`OrderErrorAlerts::is_paid_meanwhile()`), and a later payment of it is reported by its webhook; cards and wallets use `is_paid_by_another_charge()`
   - The checkout, a renewal and the webhook of the same charge may confirm it at once, each with its own copy of the order: complete a card or wallet payment with `WebhookHandler::complete_payment()`, never `payment_complete()`, which would repeat the notes, e-mails and hooks. It reads the order again under a MySQL lock
   - Read an order another request may have changed with `Helpers::get_fresh_order()`: a second `wc_get_order()` may answer from caches
   - `WebhookTest` sends the store a webhook like PagBank's, whose `reference_id` is `0:{token}`. The handler answers it with a hash of the token, which proves that the plugin was reached: `classify()` explains any other answer. Keep the payload realistic, since ModSecurity reacts to its URLs. The request leaves from the store, so a refusal is conclusive and a success is not entirely
   - `PendingOrderCheck` gives each unpaid order its own Action Scheduler action, which schedules the next one: every 20 minutes while a Pix, QR code or PagBank page is valid, daily for a boleto until 2 business days after the due date, hourly and then daily for a card under review. It applies what it finds with `WebhookHandler::apply_charge()`, and nothing while the order already has that status. The daily sweep resumes the orders without a scheduled check, except those whose last one already ran (`_pagbank_check_done`). When PagBank does not answer the last check, it is repeated for one more day. The payments of a checkout come in `orders[]` of `GET /checkouts/{id}`, which PagBank does not document; a Pix made on its page is valid for 24 hours, longer than the page

5. **Frontend Build**: `scripts/build-ui.ts` builds every entry listed in `scripts/helpers/vite-config.ts` as its own IIFE in `dist/`, with WordPress/WooCommerce packages mapped to their globals (`externals`) instead of bundled

6. **Marketplace Split Payments**: `Marketplace/MarketplaceIntegration` builds the PagBank split; `DokanIntegration` and `WcfmIntegration` only answer marketplace questions (see Marketplace Support)

7. **Restricted Access**: every gateway has an `access` setting (`everyone`, `admins`, `link`), enforced by `GatewayAccess::filter_available_gateways()` on both checkouts, so a new gateway needs `GatewayAccess::get_form_field()` in its form fields. Access links are independent of the gateways (one link lists several), live in the `woocommerce_pagbank_access_links` option and are managed through `AccessLinksApi`. Opening one stores its token in the `pagbank_access` cookie; links are checked again on every request, so deleting or expiring one revokes it at once. Store managers also pass in `link` mode

8. **Apple Pay Setup**: `ApplePaySetup` stores, per environment, the two Apple certificates and the domain association file (`woocommerce_pagbank_apple_pay_setup_{env}`), and `ApplePayApi` manages them from the settings screen. PagBank creates another key on every `/wallets/apple-pay/csr` call, so the pending CSR is stored and reused until its certificate arrives. The merchant identity key is generated on the server and must never leave it through the REST API. `ApplePaySession` requests the merchant session from Apple with mutual TLS and only accepts the hosts Apple publishes. On the checkout, the session must begin synchronously in the click (Safari), and Apple's button stops the click from bubbling, so it needs a native listener instead of `onClick`

9. **Card Form and Saved Cards**: the classic checkout and My Account print the form in `Gateways/Traits/CardFormTrait`, the Blocks checkout in `blocks/shared/components/CardForm.tsx`; both must keep the same markup, since they share `styles/public/card-form.scss`. Its selectors repeat an ID inside `:is()` to beat the `#payment` rules of themes. WooCommerce overwrites `wc-{gateway}-new-payment-method` on the Blocks checkout, so the form sends its own `pagbank_credit_card-save-card`. The label of a saved card on Blocks is WooCommerce's and only takes text, so `SavedCards::get_blocks_css()` adds the logo and the expiry with CSS, and `useSavedCardPanel` moves our content from the end of the list to under the selected card, falling back to the original place when the markup is not the expected one
   - `src/ui/shared/card-payment.ts` runs 3DS for both checkouts and turns every failure into a message for the customer: only a `CustomerError` is shown as it is, any other error goes to the console and becomes the generic message. A request without an answer for 30 seconds is given up; the bank's challenge is the customer's time and has no short limit
   - In sandbox the form offers PagBank's test cards (`SandboxCards`, null in production). Which ones, and whether they end up paid, depend on 3DS and on `threeds_allow_unauthenticated`: keep it in step with `dev/pagbank-mock/src/cards.ts` and with what the gateway does. `src/ui/shared/sandbox-cards.ts` draws the popup for both checkouts
   - `threeds_saved_cards` (credit card only) asks for 3DS on `every_purchase` (default) or `once` per card; the token keeps the outcome in `threeds_status`, empty on cards saved before it
   - Adding a card in My Account charges R$ 1 and refunds it (`CardCheck`), because storing a card does not prove it works. The charge belongs to no order: refunds are retried through Action Scheduler with a new idempotency key each time, and the merchant gets an e-mail when all of them fail

10. **Pay for order**: WooCommerce prints no address fields on `order-pay`, so `OrderPayFields` asks there for what the chosen method needs and the order lacks, or for what PagBank refused before (`_pagbank_refused_fields`). The form of WooCommerce Subscriptions that changes the card asks for them too, saving them on the subscription. What is typed is only read with the nonce the fields print: it proves they were shown, and that WooCommerce had confirmed the e-mail of the guest. The fields keep the ids of the checkout, where the 3DS script reads them. Everything on that page must come from the order, never from the cart

11. **Page Caches**: some caches ignore the headers of `CacheControl`, so a `GET` whose answer changes (order status, installments, 3DS session) also gets `getUniqueParam()` (`src/ui/shared/unique-param.ts`) in its address

### PSR-4 Autoloading

PHP classes use the namespace `PagBank_WooCommerce\` mapped to `src/core/`

### Plugin Entry Point

`pagbank-for-woocommerce.php` initializes all singleton instances and declares WooCommerce HPOS compatibility

## Code Standards

### Comments

Keep them sparse. A comment earns its place only by explaining a non-obvious
*why* — an asymmetry between branches, why a format or constant was chosen over
the obvious alternative, a constraint the code cannot show. One or two lines, not
a paragraph: state the reason once, without also adding a worked example and a
restatement. Drop anything that narrates the next line, and keep docblocks to the
summary plus the tags PHPCS demands.

### PHP
- WordPress Coding Standards (WPCS) enforced via PHPCS
- WooCommerce Coding Standards
- Configuration in `.phpcs.xml`
- Target the oldest PHP of `plugin.config.json`

#### Hook callbacks on loosely-typed hooks

PHP checks parameter types when binding the arguments, *before* the first line of
the body runs — so a guard like `if ( ! is_object( $email ) ) { return; }` can never
save a typed signature. When a hook's contract is loose, a typed callback turns a
third party's sloppy call into a fatal error that takes down the whole request, even
on stores that never used PagBank.

Treat a hook as loose when WooCommerce/WordPress themselves say so:

- core's own callback is untyped, or defaults to another type —
  `WC_Emails::order_details( $order, $sent_to_admin = false, $plain_text = false, $email = '' )`
- core documents a union — `WC_Email::$object` is `@var object|bool`
- callers register different `accepted_args`, so `WP_Hook` forwards fewer arguments
  than the signature expects (`WC_Structured_Data` registers
  `woocommerce_email_order_details` for three)
- plugins re-fire the hook from their own templates with whatever they have at hand

On those, declare no parameter types, give every parameter a default, type the
return, document with `@param mixed`, and validate in the body.
`Hooks::resolve_order()` and `Hooks::resolve_email_id()` normalise the usual
arguments; keep the guard that identifies the payment method first so the callback
is a cheap no-op for other gateways. The email hooks
(`woocommerce_email_order_details`, `woocommerce_email_attachments`,
`woocommerce_email_sent`) are the ones that bit us in practice.

Everywhere else the types stay. Hooks whose only caller is core passing a fixed type
(`woocommerce_get_order_item_totals`, `script_loader_tag`, `woocommerce_payment_gateways`,
…) keep their parameter types, and so do the internal `pagbank_*` hooks whose
`do_action` / `apply_filters` we own. Don't relax a signature without a call site
that proves the contract is loose.

### TypeScript/JavaScript
- Biome for linting, formatting and import ordering (`biome.json`)
- Strict TypeScript (`tsconfig.json`), checked with `tsc`

## Important Dependencies

### PHP
- `giggsey/libphonenumber-for-php-lite`: Phone validation. The full package adds 17 MB of geocoding, carrier and time zone data that the plugin does not use

### TypeScript
- `autonumeric`: Currency input formatting
- `card-validator`: Credit card validation
- `axios`: HTTP client
- `date-fns`: Date utilities

## Testing Notes

- PHPUnit configured in `phpunit.xml` with bootstrap at `tests/bootstrap.php`
- Tests run inside Docker container via `scripts/phpunit.sh`
- Unit tests live in `tests/Validators`, `tests/Presentation` and `tests/Marketplace`. They run without WordPress: `tests/bootstrap.php` shims the few WordPress/WooCommerce functions and classes the code under test touches, so extend it when a test needs more; Dokan and WCFM stand-ins live in `tests/stubs/`, which it loads
- `e2e/` holds the Playwright tests. They share one site, one cart and one mock, so they run one at a time, reset the mock before each test and read orders through `/__mock/orders`. `e2e/README.md` describes each test and the known gaps: keep it in sync
- `scripts/smoke-test.sh` exercises the built plugin on a running wp-env site (see Continuous Integration)

## Build Output

- Vite outputs to `dist/` (scripts by entry name, `dist/styles/`, `dist/images/`)
- `scripts/export.ts` zips only `dist/`, `languages/`, `src/core/`, `src/templates/`, `vendor/` (installed with `--no-dev`), `composer.json`, the main plugin file and `readme.txt`, dropping dotfiles and `vendor/bin`
- `readme.txt` has a placeholder instead of the changelog: `scripts/export.ts` replaces it with `changelog/X.Y.Z.md` of every version, newest first, because WordPress.org cuts the section after 5,000 words. A change stores notice goes in the file of the open version, one `* ` item per line, without dates
- `scripts/verify-export.ts` then rejects development files, sources, source maps and dev dependencies, and requires every `dist/...` path the shipped PHP references, the pt_BR `.po` and `.mo` and the JSON file of every script the `.po` references to exist in the zip (the `.pot` is left out)

## Continuous Integration & Releases

`.github/workflows/ci.yml` runs on every pull request (and is reused by the release). The `changes` job maps the changed files to the php, ui and plugin areas and pull requests skip the jobs of untouched areas; `CI result` aggregates every job and is the only required check, so a new job must be added to its `needs`, and a new path that affects a job must be added to the `changes` patterns:

- PHPCS (errors fail, warnings are annotated), PHPStan, PHPUnit on every PHP of `plugin.config.json`, Biome, `tsc`, the mock's tests, the tests of `scripts/`
- commitlint on every commit and on the PR title, which becomes the squash commit on `main`; commit body lines are limited to 100 characters
- Branch name: pull requests into a `release/X.Y.Z` release branch must come from `<type>/<name>` (Conventional Commits types, lowercase) or `renovate/...`, and pull requests into `main` from a `release/X.Y.Z` branch whose `package.json` has that version, or from `docs/`, `test/`, `build/`, `ci/` or `chore/` when they do not change the plugin (`scripts/check-branch.sh`). Name new branches that way; a layer of a stack must be typed too, since its base is the typed branch below it
- Versions and requirements: `check:version`, on every pull request
- Package: a production build with the compiled translations, `scripts/check-translations.ts` against a fresh `make-pot` (every string translated in the pt_BR `.po`, with references that still place it in the right `.mo`/JSON files), then the zip and its verification
- Plugin Check on the zip. It also scans `src/templates/`, which `.phpcs.xml` leaves out
- Smoke test on the oldest supported stack and the latest one, from `plugin.config.json`; it warns when a WordPress or WooCommerce newer than `tested` is out
- End-to-end tests with the zip installed and PagBank mocked, split with `--shard` between jobs that each set up a site of their own, in `e2e.yml`, which the deploy calls too; the ones of WooCommerce Subscriptions run in its `subscriptions` job, which takes every `e2e/subscriptions*.spec.ts`. `--fully-parallel` lets Playwright split a file, so a test cannot depend on another one of its file. When the jobs get slow, add a shard to the matrix

`new-versions.yml` runs every day, outside the pull requests: `scripts/new-versions.ts` finds the versions of WordPress, WooCommerce and the other plugins that have no verdict yet (kept in an Actions cache), and `new-version.yml` runs `e2e.yml` with each one, runs its failures again with the new and the previous version, and opens an issue for what only the new one breaks. A plugin that the tests start to use needs an entry in `COMPONENTS` in `scripts/helpers/new-versions.ts`. The repository is public: nothing of WooCommerce Subscriptions but the names of the tests may leave those jobs.

What this means when changing code:

- Write translatable strings in English. Changing one, or moving it to another file, requires a production build, `pnpm make:translations`, the Portuguese for every new or changed string in `languages/pagbank-for-woocommerce-pt_BR.po` (empty `msgstr` or `#, fuzzy`, listed by the script), `pnpm make:translations` again, and committing the `.po`
- A new gateway needs its id in `GATEWAYS` in `scripts/smoke-test.sh`; a new enqueued asset must be produced by the build
- Do not edit the plugin version, nor the minimum and tested versions, in the files that repeat them: they come from `package.json` and `plugin.config.json` through `scripts/helpers/metadata.ts`, where a new place must be added; `pnpm bump` also fixes the `composer.lock` content-hash, which depends on the `composer.json` version

Stacked pull requests: split a large change with `gh stack init --base release/X.Y.Z feat/a`, then `gh stack add feat/b` for each layer; `gh stack init` otherwise bases the stack on `main`. Each layer is a typed branch whose PR targets the one below it, and every PR is held to the release branch's rules (`CI result`), with CI running on its own diff. Keep a stack's branches in one worktree, since git refuses to check out a branch another worktree holds, and `gh stack rebase`/`sync` switch between them. Merging a PR also merges every unmerged PR below it, bottom-up, and GitHub retargets the next one to `release/X.Y.Z`; auto-merge does not work on stacks.

Releases: create `release/X.Y.Z` from `main`, bump and fill `changelog/X.Y.Z.md` on a `chore/` branch merged into it, merge `release/X.Y.Z` into `main`, then run the **Release** workflow from `main`. It tags `X.Y.Z` (no `v`, matching the WordPress.org SVN tags) and publishes the zip with a build provenance attestation and the changelog entry as notes.

WordPress.org: **Deploy to WordPress.org** creates `tags/X.Y.Z` from the release zip, waits for the zip WordPress.org publishes for it, runs `e2e.yml` with that download and only then updates `trunk/` and `assets/`, which is when stores get the version. **Update the WordPress.org assets** sends `wordpress_org_assets/` alone. Both write through `scripts/wordpress-org-commit.sh`, which mirrors the folders, deletions included.

## WooCommerce Integration Points

- **Subscriptions Support**: Handles recurring payments for WooCommerce Subscriptions. A change of card (`change_subscription_card()`) charges and refunds R$ 1 like the cards added in My Account, outside the subscription: anything saved on a subscription is copied to its renewal orders. WooCommerce Subscriptions validates that form on `wp_loaded`, before `is_checkout()` works. A failed renewal paid by the customer goes through the checkout, with the order in the cart, and is charged like a first payment (`is_failed_renewal()`); its card waits in `_pagbank_renewal_payment_token_id` of the renewal order and only reaches the subscription when WooCommerce Subscriptions confirms that the order was paid. So does the customer data PagBank refused in that renewal (`RenewalCorrections`), and nothing else the customer changed. What is refused in a change of card is remembered in the session, never in the subscription
- **Address of a subscription**: it is changed on the subscription, not in the account. For customers with a subscription PagBank renews, `SubscriptionAddresses` removes the option of WooCommerce Subscriptions that copies the address of the account to all of them (checked by default there), and adds the button to change the billing address of one, which WooCommerce Subscriptions only has for shipping. When My Account changes the address of a subscription, WooCommerce Subscriptions only copies the core fields. `SubscriptionAddresses` adds ours to each subscription it saves during `woocommerce_customer_save_address`, in the interop meta and in the Blocks copy, and fills the form of a single subscription with its own values. It leaves to WooCommerce Subscriptions which ones the customer may change. For a single one, the request ends at priority 10 of that hook, so callbacks that must run go before it. When a failed renewal is paid at the checkout it copies the new core address at once, even if the payment is refused, so the number and neighborhood follow it there too, and only them: the document waits for the payment (`RenewalCorrections`)
- **HPOS Compatibility**: Declared compatible with High-Performance Order Storage
- **Payment Tokens**: Supports saving credit cards for future use
- **Refunds**: Online refund support (total and partial)
- **Order Status Sync**: Webhook automatically updates order status

## Marketplace Support

Split payments for Dokan and WCFM Marketplace. `MarketplaceIntegration` (abstract) owns the PagBank side; each subclass answers the marketplace questions: `get_product_vendor_id()`, `get_vendor_earnings()` (what the marketplace's own commission math pays each vendor) and `record_vendor_payouts()` (book in the marketplace ledger that PagBank already paid them). `SplitPayment` holds the pure helpers.

- **Loading**: registered on `plugins_loaded` (the marketplaces load after us alphabetically). Only one integration runs; Dokan wins if both are active. WCFM Core alone is not WCFM Marketplace and gets no integration.
- **Vendor account**: user meta `pagbank_account_id`, `ACCO_` + UUID, validated and normalised by `save_vendor_account_id()`, shared by both marketplaces. Products of vendors without a valid id are not purchasable.
- **Vendor connect** (`VendorConnect`): instead of typing the id, a vendor on their own payment settings can log in to PagBank in a popup. It authorizes the store's `application_id` with `accounts.read` (PagBank refuses an authorization without a scope), the callback (`pagbank_vendor_connect_callback`, PKCE verifier in a per-user transient) keeps only the token response's `account_id`, revokes the token right away and stores the result in another per-user transient. PagBank's login page severs `window.opener`, so the popup cannot `postMessage` back: the dashboard polls `pagbank_vendor_connect_status` until the result arrives, and the callback page closes itself. The environment is the one of the enabled split gateways; the button is hidden when the store is not connected there, and for staff or admins editing a vendor.
- **PagBank rules** (developer.pagbank.com.br, "Divisão de pagamento"): `charges[].splits` with `method: FIXED`; the token owner must be a receiver and keep at least PagBank's fees of the whole charge, which only it pays (`AMOUNT_TOO_SMALL` otherwise, seen in the sandbox); receivers add up to the charge exactly; each account once. The store is the receiver of the remainder, buyer-paid interest included, although PagBank keeps that interest on a charge without split (a production statement showed it; with split it was not checked); `SplitPayment::fit()` trims vendor shares that would leave it nothing.
- **Gateways**: split only for credit card, Pix and boleto (the only ones PagBank documents). With vendor items, the other PagBank gateways are hidden (`woocommerce_available_payment_gateways`, which the Store API honours too) and refuse to charge as a fallback.
- **Vendor without account at payment**: the checkout throws; a subscription renewal goes through without that vendor's share (the marketplace keeps owing it) instead of failing on cron.
- **Order meta**: `_pagbank_split` (vendor => account, cents sent), `_pagbank_split_id` (from the charge's `SPLIT` link, via the `pagbank_order_created` action the card/Pix/boleto gateways fire), payout flags. When the webhook pays the order with a charge it did not know, `pagbank_order_charge_replaced` does the same with that charge. Payouts are booked on `woocommerce_payment_complete` / processing / completed, once, under a MySQL `GET_LOCK` per order (the webhook and the synchronous card flow can confirm the same payment at once). Under the lock, read the order with `Helpers::get_fresh_order()`: `wc_get_order()` answers from the caches of the request, with HPOS too. Everything that changes the ledger takes the lock of the order the buyer paid, refunds of the sub-orders included, and what times out waiting for it is retried with Action Scheduler (`retry_later()`), never skipped. `pagbank_order_created` is not fired for a declined charge, so `reopen_vendor_payouts()` uses it to clear the flags when an order is charged again; on Dokan only once PagBank returned the previous charge, and a payout still offsetting a completed sub-order is replaced when the new one is booked.
- **Refunds**: without receivers PagBank debits every one of them pro rata, so `SplitRefund` names who pays (`splits` of `/charges/{id}/cancel`) whenever pro rata would take money from the wrong vendor: `get_refund_parts()` says how much of each vendor's sale a refund returns (Dokan: the vendor of the sub-order; WCFM: the refund's items, null when only a total was typed and more than one could have sold it, which refuses a partial refund). Once a refund of a charge named receivers, PagBank wants them on all the next partial ones, so `_pagbank_split_debits` adds up who paid what. If PagBank refuses the receivers (an error of the split, never a missing balance), the refund fails and an order note says why: it never falls back to pro rata, which would debit the other vendors. The sandbox refunds nothing: this format comes from PagBank's docs and was never seen in production. Dokan: refunds go through the sub-orders (the parent that has them only accepts its installment interest, which no sub-order holds and the store pays). An order charged again includes the interest of the earlier charges, and what was refunded of those no longer counts; `woocommerce_order_refunded` reduces each booked payout by what PagBank took, and payouts are only booked once Dokan counts the order in the vendor balance (`dokan_withdraw_get_active_order_status()`), or the balance would go negative. A charge cancelled in PagBank (`pagbank_order_cancelled`: panel refund, chargeback) takes back the payouts of the sub-orders Dokan cancelled; a charge cancelled because the sub-orders refunded it all is told apart by the charge id kept on each of their refunds (`add_sub_order_refunds()`). WCFM never claws back a paid commission, so only a note is added; WCFM settles commission rows whole, so a payout short of the commission settles them all and notes the shortfall. Orders split by 2.0.3 and earlier (no `_pagbank_split`) get their WCFM payouts rebuilt from the commissions.
- **WCFM renewals**: WCFM reads the payment method while the renewal is created, to deduct its transaction charge, and WooCommerce Subscriptions only sets it afterwards, so `set_renewal_payment_method()` does it before the items are copied (without HPOS, WCFM writes the commissions on the first save of an order with items); manual renewals are left alone. The renewals 2.0.x split have no commission in WCFM, and nothing in the store says what was sent, so `WcfmRenewalRepair` asks PagBank (the charge's `SPLIT` link, then `GET /splits/{id}`) once per site, in Action Scheduler batches (`pagbank_wcfm_renewal_repair` holds the progress). It only records a paid, not refunded renewal without any row whose receivers match today's commissions; anything else is left out, with an order note when PagBank shows a split or does not answer. It backdates the rows and sends no message. Nothing else may record those renewals (`is_left_to_repair()`): that would book a payout nobody confirmed.
- **Fee of the store**: PagBank takes the fee of the whole charge from the store and refuses the split when its share is smaller (`AMOUNT_TOO_SMALL`, charging nobody). `SplitFeeGate` compares the share with the fee calculator, which only answers in production, and hides Pix, boleto (`woocommerce_available_payment_gateways`) and the plans with interest passed on (`pagbank_installment_plans`). There is no order yet, so `estimate_vendor_earnings()` estimates from the cart and must never go above the real earnings; whatever is unknown is let through. The plans without interest are shown before the card is typed, so there only PagBank's refusal stops them.
- **Refused splits**: PagBank errors about `splits`/`receivers` surface as the `split` alert of `OrderErrorAlerts`, and the fee ones as `split_fee`, which no successful order clears.
- **Dev data**: `pnpm marketplace <dokan|wcfm|off>`; `--sandbox` gives the vendors the real sandbox accounts of the main checkout's `.env`; see README "Marketplace testing".

## Checkout Fields & Third-Party Interop

The plugin ships its own Brazil-specific checkout fields — no external plugin is required:

- **Classic checkout**: `LegacyCheckoutFields` registers a person type selector (`billing_persontype`, '1' = CPF / '2' = CNPJ) toggling between `billing_cpf` and `billing_cnpj` (the core `billing_company` is relabeled "Razão Social" and required for legal persons), plus address number, neighborhood and cellphone via `woocommerce_billing_fields`/`woocommerce_shipping_fields`. Because the field keys match the interop contract, WooCommerce persists order/customer meta automatically.
- **Blocks checkout**: `CheckoutBlocksFields` registers `pagbank/persontype` (select, '1'/'2'), `pagbank/cpf`, `pagbank/cnpj` (conditionally visible via Opis JSON Schema rules referencing `customer.address`; `customer` must be their top-level key, since WooCommerce 9.9 ignores a whole schema and then shows and requires every field), `pagbank/company` (Razão Social — only when the store hides the core company field), `pagbank/address-number`, `pagbank/neighborhood` and `pagbank/cellphone` additional checkout fields. `pagbank/tax-id` is the pre-split legacy field, still read as fallback in `ApiHelpers`.

Interop meta contract (shared with third-party plugins): order meta `_billing_persontype` ('1' = CPF, '2' = CNPJ), `_billing_cpf`, `_billing_cnpj`, `_billing_number`, `_billing_neighborhood`, `_billing_cellphone`; customer meta uses the same keys without the leading underscore. The optional fields add `_billing_ie` (digits, `ISENTO` or empty), `_billing_im`, `_billing_rg`, `_billing_birthdate` (`Y-m-d`) and `_billing_gender` (Portuguese values), in the formats of the other plugins, plus our own `_billing_ie_indicator`.

`ExtraCheckoutFields` defines the optional fields once for both checkouts, My Account and the order screen: who sees each one, its validation and the conversion between the field and the interop value. They are off by default.

The merchant chooses per group whether it is shown and required, and the name of each field, in **WooCommerce > Settings > PagBank** (`GeneralSettings`, a React screen in `src/ui/entries/admin/general-settings` saved through `pagbank/v1/settings/checkout`). `CheckoutFieldsSettings` holds the option, its defaults (today's behaviour) and `normalize()`, which keeps the document, number, neighborhood and cellphone on because PagBank needs them (the cellphone for 3DS). Its `person_types` (`both`, `individual`, `company`) removes the selector: read the type through `fixed_person_type()`, and orders still record `_billing_persontype`. The fields are hidden, optional and cleared from the order when the country is not Brazil. Read labels through it, never hardcode one. Decisions are in `docs/checkout-fields.md`: keep it in sync.

`PostcodeLookup` asks the postal code services from the server, never from the browser, and only exists while `postcode_lookup` is on. While it is ours, the postal code comes before the street in the BR locale (`is_postcode_first()`), which orders both checkouts and My Account. `src/ui/shared/address-lookup.ts` marks the rows of the address with `data-pagbank-address` (`hidden` until the postal code while `address_after_postcode` is on, `loading` during the lookup): never leave the customer without the fields, so a failed lookup and a refused order show them. `resolve_lookup_provider()` and `resolve_mask_providers()` / `resolve_blocks_mask_providers()` say who looks the address up and who formats each field (`CheckoutFieldsSettings::MASKS`); both checkout scripts only act on the fields listed there. `src/ui/shared/phone-country.ts` hides the phone of the form behind its own field and writes the whole number back to it, so read the phone from the form's field and take a value with `+` as foreign. A new external service must be described in `readme.txt` and diverted in `dev/mu-plugins/pagbank-mock.php`.

Who shows a group is resolved **per field group**, never per plugin: `LegacyCheckoutFields::resolve_providers()` is a pure function mapping the detected plugin state and those settings to `pagbank`, `brazilian_market`, `linknacional` or `nobody` for each group, `resolve_provides()` reduces it to "leave it out", and `plugin_state()` reads the state from the options. The Blocks checkout uses `resolve_blocks_providers()`/`resolve_blocks_provides()`, the same map without Brazilian Market, which only adds fields to the classic checkout. Deferring on a whole plugin would leave the checkout without the groups that plugin does not actually add, which is how an address could reach PagBank with no number.

Per group, per plugin:

| Group | Brazilian Market | LinkNacional |
| --- | --- | --- |
| document (persontype/CPF/CNPJ) | `wcbcf_settings['person_type'] !== 0` | `woo_better_calc_person_type_select !== 'none'` |
| address number | always, while active | `woo_better_calc_number_required === 'yes'` (default `no`) |
| neighborhood | always, while active | `woo_better_calc_enable_neighborhood_field === 'yes'` (default `no`) |
| cellphone | `wcbcf_settings['cell_phone']` in `1`/`2` (own field) or `-1` (relabels the core phone) | always, while active: it manages the phone itself (`woo_better_calc_phone_mode`), with an optional `billing_cellphone` of its own since 5.x, so our Celular would duplicate the role |
| ie | `isset( wcbcf_settings['ie'] )`, person type 1 or 3 | `woo_better_calc_enable_ie_field === 'yes'`, person type `legal` or `both` |
| im | never | `woo_better_calc_enable_im_field === 'yes'`, person type `legal` or `both` |
| rg | `isset( wcbcf_settings['rg'] )`, person type 1 or 2 | `woo_better_calc_enable_rg_field === 'yes'`, person type `physical` or `both` |
| birthdate, gender | `isset( wcbcf_settings[...] )` | `woo_better_calc_enable_{birthdate,gender}_field === 'yes'` |

IE, IM and RG belong to one person type (`person_type` in `CheckoutFieldsSettings::GROUPS`). `resolve_person_type()` says which one the customers of a checkout are; when LinkNacional asks for both documents in its single field it returns null, and ours of those groups resolve to `unavailable`.

Plugin detection:
- **Brazilian Market on WooCommerce** (`woocommerce-extra-checkout-fields-for-brazil`): detected via `class_exists( 'Extra_Checkout_Fields_For_Brazil' )` — never use `Extra_Checkout_Fields_For_Brazil_Front_End` (the LinkNacional plugin ships a stub of it). Settings option: `wcbcf_settings` (`person_type` 0=off/1=both/2=CPF/3=CNPJ, `cell_phone`). Classic checkout only (no Blocks support). Deprecated path: when active, a dismissible admin notice (`LegacyCheckoutFields::maybe_render_brazilian_market_deprecation_notice`) recommends deactivating it — the plugin is unmaintained (no alphanumeric CNPJ support) and compatibility will eventually be dropped. Dismissing stores a per-user timestamp (AJAX + user meta) that snoozes the notice for 24h; it reappears while the plugin stays active.
- **Calculadora de Frete e Campos Checkout para o Brasil** (LinkNacional, `woo-better-shipping-calculator-for-brazil`): detected via `defined( 'WC_BETTER_SHIPPING_CALCULATOR_FOR_BRAZIL_VERSION' )`. Option: `woo_better_calc_person_type_select` (`none|physical|legal|both`). Supports Blocks via its own Store API `extensions` namespaces (`woo_better_person_type`, `woo_better_number_validation`, `woo_better_neighborhood`), writing the same `_billing_*` interop meta, gated by the same options as the classic checkout. Its Blocks scripts save what is typed only after a pause (debounce).

When either plugin provides a field group, the native fields for that group are not inserted. `ApiHelpers` reads the Blocks additional fields first and falls back to the legacy `_billing_*` meta, so every combination resolves.

My Account address pages: WooCommerce adds every address-location Blocks field to the edit address form, next to the classic fields that `woocommerce_billing_fields` inserts there too. `CheckoutBlocksFields::maybe_deregister_on_my_account()` deregisters the `pagbank/*` fields on the `edit-address` endpoint, so the classic fields (ours or a third-party plugin's) are the only editor. Deregistering, not filtering the form, matters: WooCommerce saves every registered additional field missing from the POST as empty. The two customer meta stores stay in sync both ways: Blocks writes also go to the interop keys (`save_field_to_legacy_meta`), a My Account save is mirrored back to `_wc_{group}/pagbank/*`, and each side falls back to the other when empty (`get_customer_meta()`, `default_from_legacy_meta()`).

## Development Environment Details

- WordPress runs on PHP 8.3 from the image in `docker/wordpress/` (WP-CLI pinned to the version CI installs, since `make-pot` output differs between releases; msmtp; no Xdebug); `pnpm wp` runs WP-CLI inside it as `www-data`, which the entrypoint maps to the host user's UID/GID; Apache logs go to `docker compose logs wordpress`
- Development mode: `WP_ENVIRONMENT_TYPE=development`, `WP_DEBUG`, `WP_DEBUG_DISPLAY` and `SCRIPT_DEBUG` on, `WP_DEBUG_LOG` at `logs/debug.log`
- To try PHP 8.6, change the `FROM` of `docker/wordpress/Dockerfile` and turn `WP_DEBUG_DISPLAY` off: the deprecations WooCommerce 11.4 prints before the headers break the login
- Database: MariaDB; PHPMyAdmin on port 8081 (or `PHPMYADMIN_PORT` in a worktree)
- Plugin mounted as volume for hot-reload
- PHP settings in `docker/wordpress/php.ini`; Apache vhosts in `docker/wordpress/apache.conf` and `apache-ports.conf`, which listen inside the container on the published ports so loopback requests to `WP_URL` work
- `mail()` goes to Mailpit; the WP-CLI download cache in `~/.wp-cli/cache` is shared by every worktree
- PagBank webhooks arrive through a Cloudflare quick tunnel (`webhook-tunnel`, `*.trycloudflare.com`) that only reaches the `webhook-proxy` Caddy service, which forwards exactly `POST /wc-api/pagbank_woocommerce_handler` (no query string) to WordPress with the `WP_HOST:WP_HTTP_PORT` Host header and answers 404 to the rest; never point the tunnel at WordPress itself, the admin is `wordpress`/`wordpress`. `webhook-url` (`docker/webhook-tunnel/sync-url.sh`) polls cloudflared's `/ready` and `/quicktunnel` metrics, writes `PAGBANK_WEBHOOK_SITE_URL` to `wp-config.php` and deletes it when the tunnel stops. `pnpm tunnel:url` prints the webhook URL, `docker compose logs webhook-proxy` shows the requests, the `pagbank_webhook` WooCommerce log shows how they were handled, and `PAGBANK_WEBHOOK_TUNNEL=0` leaves the three services out
