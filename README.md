# PagBank for WooCommerce

WordPress plugin that adds PagBank payments to WooCommerce: credit card, debit card, Pix, boleto, Pay with PagBank and Checkout PagBank, on both the classic and the Blocks checkout. Google Pay and Apple Pay are in development behind feature flags, for the Blocks checkout on WooCommerce 10.6 or newer.

This README covers development. The store-facing description and installation guide live in [`readme.txt`](readme.txt), and the changelog in [`changelog/`](changelog), one file per version. The production zip has both together, which is what WordPress.org publishes.

## Features

- Transparent checkout for every payment method, on classic (shortcode) and Blocks checkout
- Card tokenization, installments with or without interest passed on to the customer, 3D Secure authentication, and saved cards, which customers can also add in My Account
- Pix QR codes and boleto bank slips on the order page and in customer e-mails
- Full and partial refunds from the order screen
- Order status kept in sync through PagBank webhooks, with a test of whether the hosting blocks them and a periodic check of the unpaid orders, and a choice of the status of the paid ones
- E-mail and admin alerts for a lost PagBank connection and for errors only the store can fix
- Payment methods restricted to administrators or to people with an access link
- WooCommerce Subscriptions renewals
- Split payments for Dokan and WCFM marketplaces
- Brazilian checkout fields (CPF/CNPJ, number, neighborhood, cellphone and, off by default, state and municipal registration, RG, date of birth and gender), with a country selector for the phones, an address lookup by postal code and formatting while typing, that defer to Brazilian Market on WooCommerce or LinkNacional's Campos Checkout Brasileiro when they are active, with the person types the store sells to and the names, required and disabled fields chosen in **WooCommerce > Settings > PagBank** (see [`docs/checkout-fields.md`](docs/checkout-fields.md))

## Requirements

| | Version |
| --- | --- |
| PHP | 8.1 to 8.6 |
| WordPress | 6.7+ |
| WooCommerce | 9.9+ |

These come from [`plugin.config.json`](plugin.config.json), with the versions the plugin was tested up to. After editing it, run `pnpm sync:metadata`, which updates the plugin header, `readme.txt`, `composer.json`, `.phpcs.xml` and this table, and commit everything. CI reads it for its PHP versions and refuses files that do not match.

Development also needs Docker, Node 26 (`mise.toml`) and pnpm (the version is pinned in `package.json`).

## Getting started

```bash
pnpm install
pnpm run setup
```

`pnpm run setup` installs the dependencies, starts the Docker stack, builds the assets and installs WordPress with WooCommerce and Storefront as a Brazilian store, in Portuguese and in BRL, with the plugin active: WooCommerce's sample products, one sample order per payment outcome (`scripts/seed-orders.php`, 3DS results included), the shop as the home page, the Blocks checkout at `/checkout/` and the shortcode one at `/legacy-checkout/`, and no sidebar on any page. Brazilian Market and LinkNacional's Brazilian checkout fields plugins are installed but inactive, so the plugin's own fields are the ones in use; activate one to test the interop. The Astra and OceanWP themes are installed but inactive too (see [Themes](#themes)). The site runs in development mode: `WP_DEBUG` and `SCRIPT_DEBUG` on, errors shown and logged to `logs/debug.log`. The setup is safe to run again; on a site that already existed it changes the language, but not the titles of the pages. Use `pnpm run setup`, not `pnpm setup`, which is a built-in pnpm command.

| Service | URL |
| --- | --- |
| WordPress | http://wordpress.localhost (user `wordpress`, password `wordpress`) |
| phpMyAdmin | http://localhost:8081 |
| Mailpit | http://localhost:8025 (every e-mail the site sends) |
| PagBank mock | http://localhost:8082 (only used in [mock mode](#mocked-pagbank-api)) |

The repository is mounted as `wp-content/plugins/pagbank-for-woocommerce`, so PHP changes apply on reload. HTTPS is served on port 443 with a self-signed certificate unless you place your own `.crt` and `.key` in `certs/`. The WordPress image is built from `docker/wordpress/`, with WP-CLI inside it and no Xdebug.

### Themes

Storefront is the active theme. Astra and OceanWP give the classic checkout a narrow payment column (OceanWP also adds its sidebar) and restyle its inputs, so check changes to `/legacy-checkout/` with them too:

```bash
pnpm wp theme activate astra       # or oceanwp
pnpm wp theme activate storefront  # back to the default; running the setup again does it too
```

### PagBank connection

Connect the plugin to PagBank once on the main checkout, then save the connection to its `.env` (gitignored):

```bash
pnpm pagbank:save-credentials
```

Every setup, in any worktree, loads the sandbox and production connections from there, so no worktree needs a new OAuth. A new site starts with every PagBank gateway enabled on sandbox, even when production is connected too. Run the command again whenever you reconnect.

### Mocked PagBank API

The site can talk to a mock of PagBank instead of the real API: no account, no Internet, and outcomes that are hard to get from the sandbox. The setup uses the mock by itself when there is no saved connection; `PAGBANK_MODE=mock pnpm run setup` forces it.

```bash
pnpm pagbank mock      # every PagBank request goes to the mock
pnpm pagbank sandbox   # back to the real API
pnpm pagbank status    # which one is in use
```

Each mode keeps its own connection, so the real token never reaches the mock and the mock's never reaches PagBank. While the mock is in use, the admin bar shows a badge that links to its dashboard, at http://localhost:8082 (`PAGBANK_MOCK_PORT` in a worktree's `.env`). There you can pay, decline, cancel or refund an order, resend its webhook, read every request, and choose how the next one fails: declined by the issuer or the antifraud, account without a Pix key, refused token, PagBank down, timeout and so on. The same actions are an HTTP API under `/__mock/`, which the tests use.

How it behaves:

- Cards are encrypted by PagBank's real browser SDK. The mock owns the key, so it reads the number and follows [PagBank's test cards](https://developer.pagbank.com.br/reference/cartoes-de-teste); any other number is approved.
- 3D Secure, which every debit payment needs, only works with [PagBank's 3DS cards](https://developer.pagbank.com.br/reference/criar-pagar-pedido-com-3ds-validacao-pagbank), on the mock and in the real sandbox: `4000 0000 0000 2701` authenticates silently, `4000 0000 0000 2503` asks for a challenge and `4000 0000 0000 2370` is never authenticated (credit is still approved, debit is declined). Any other card, the ordinary test cards included, answers `AUTH_NOT_SUPPORTED`. The dashboard lists them all and can force one outcome.
- While a card gateway is in sandbox, mocked or not, its form has a **Test cards** button that fills in the card for each outcome, chosen by the settings of the store.
- Pix and boleto stay pending until you pay them. The dashboard can turn on the [simulator by amount](https://developer.pagbank.com.br/reference/simulador) instead; the products `test-50` to `test-350` sit in its ranges.
- Split payments are checked: sum, repeated receivers and the store's own account.

The mock is a development tool only. It lives in `dev/`, the plugin has no code for it, and `pnpm export` fails if the zip contains or mentions it. The diversion is a must-use plugin (`dev/mu-plugins/pagbank-mock.php`) loaded from `wp/`, which refuses to run unless `WP_ENVIRONMENT_TYPE` is `development`.

#### Checking the mock against the sandbox

`dev/pagbank-mock/fixtures/` holds what the real sandbox answered, and `pnpm test:mock` fails when the mock answers something else. `dev/pagbank-mock/src/contract.ts` records where each answer comes from; `docs` and `assumed` ones were never seen. The sandbox answers an empty 400 to everything under `/charges/`, so the `refund` and `installments` fixtures were captured by hand in production and `--sandbox` never sends those scenarios. PagBank refuses a refund for up to a minute after the payment or another refund, and never accepts the same `x-idempotency-key` twice, not even after a refusal: the dashboard can reproduce the refusals, and the mock always enforces the key. To capture again (`dev/pagbank-mock/capture/scenarios.ts`):

```bash
pnpm pagbank:capture                      # mock only: nothing leaves your machine
pnpm pagbank:capture --sandbox            # run every scenario in the real sandbox
pnpm pagbank:capture --sandbox pix boleto # only these
```

With `--sandbox`, it uses the connection from `pnpm pagbank:save-credentials`, saves the answers to `dev/pagbank-mock/fixtures/` without tokens or account ids, and lists what the mock answers differently. Read the fixtures before committing them. `--slow` waits for what PagBank settles after five minutes, `--webhook "$(pnpm --silent tunnel:url)"` asks for webhooks, and the `split` scenario needs [two seller accounts](#real-sandbox-accounts). It never uses production.

### Test data

Besides WooCommerce's sample products, the setup creates:

| Data | Details |
| --- | --- |
| `customer` / `customer` | Person with CPF, address and cellphone filled in |
| `company` / `company` | Company with CNPJ `11.222.333/0001-81` |
| `test-50`, `test-150`, `test-250`, `test-350` | Virtual products in the ranges of PagBank's Pix and boleto simulator |
| `test-1200`, `test-1999` | R$ 1.200,00 for installments and R$ 19,99 for rounding |
| Coupon `teste10` | 10% off and free shipping |
| Dokan and WCFM | Installed and seeded, inactive; see [Marketplace testing](#marketplace-testing) |
| Campos Checkout Brasileiro (LinkNacional) and Brazilian Market | Installed, inactive; `pnpm checkout-fields <linknacional\|brazilian-market>` activates one with its fields on, and `off` goes back to the plugin's own fields |

WooCommerce Subscriptions is a paid plugin that cannot be downloaded or committed here. Put your copy, as a zip or as a folder, in `private-plugins/` of the main checkout: git ignores it, every worktree reads it, and the setup installs the plugin and seeds its products. It stays inactive until `pnpm subscriptions on`; see [Subscriptions](#subscriptions).

### PagBank webhooks

The stack gets a public HTTPS address for PagBank's notifications from a [Cloudflare quick tunnel](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/do-more-with-tunnels/trycloudflare/), with no account needed. The tunnel only reaches a Caddy proxy (`docker/webhook-tunnel/Caddyfile`) that forwards `POST /wc-api/pagbank_woocommerce_handler` to WordPress and answers 404 to everything else, so the admin and the rest of the site stay private. The address changes on every start; the `webhook-url` service writes it to `PAGBANK_WEBHOOK_SITE_URL` in `wp-config.php` and removes it when the tunnel stops, so new orders always carry a live notification URL.

```bash
pnpm tunnel:url                                     # current webhook URL; the setup prints it too
docker compose logs -f webhook-proxy                # every request that came through the tunnel
PAGBANK_WEBHOOK_TUNNEL=0 docker compose up -d       # run without the tunnel (or set it in .env)
```

What the plugin did with each webhook is logged under the `pagbank_webhook` source in WooCommerce > Status > Logs. PagBank also posts `notificationCode=...&notificationType=transaction`, the notification of its older API, to the same address: the plugin ignores it on purpose, since the JSON webhook of the same payment is the one it uses. Personal data is hidden in the logs; `define( 'PAGBANK_SAFE_REQUEST_LOG', false );` in `wp-config.php` shows it, for debugging. Quick tunnels have no uptime guarantee, so an order created before a restart keeps the old, dead URL.

### Parallel worktrees

Each git worktree runs its own stack, with its own WordPress in `wp/`, database volume and ports, so several branches (or several AI agents) work at once without touching each other. `pnpm worktree:env`, which the setup runs first, reserves a free slot of host ports and writes them to the worktree's `.env`. WordPress is then served at `http://wordpress-<worktree>.localhost:<port>`; phpMyAdmin and Mailpit are on `localhost` at the ports in `.env`. The main checkout reserves nothing and keeps the URLs above.

A worktree's stack only runs when you start it, so idle worktrees cost nothing:

```bash
pnpm run setup        # first time: installs and configures the site, then leaves the stack running
docker compose stop   # done for now
docker compose up -d  # back to work, same ports and data
```

[Orca](https://www.onorca.dev) prepares and cleans up each worktree through `orca.yaml`:

- On creation, `scripts/worktree-setup.sh` clones `vendor/` and `certs/` from the main checkout, installs the dependencies and reserves the ports; agents wait for it, and it starts no stack
- If the [CodeGraph](https://www.npmjs.com/package/@colbymchenry/codegraph) CLI is installed, it also builds the worktree's own code index in `.codegraph/` (`scripts/worktree-codegraph.sh`)
- On deletion, `scripts/worktree-remove.sh` stops the stack and deletes its database volume, `wp/` and `logs/`

Orca reads the deletion hook from the main checkout's `orca.yaml`, so it is skipped while the branch checked out there has none; save the same command in Project Settings › Hooks to cover that. From the CLI, pass `--run-hooks` to `orca worktree rm`.

Without Orca, run `bash scripts/worktree-setup.sh` in the new worktree and `scripts/worktree-remove.sh` before deleting it.

The WordPress container runs as `www-data` remapped to the UID and GID of the host user who owns the checkout, so `wp/`, `logs/` and the WP-CLI cache stay writable and deletable from the host; on start it also hands over what an older stack left owned by `www-data` (33) or `root`. `scripts/worktree-remove.sh` stops the stack, drops its database volume and deletes both folders, through a throwaway container when a plain `rm` is denied.

Each worktree gets a block of ten ports from 20010 to 20999, starting at a slot derived from its path and moving on when those ports are busy or taken by another worktree: WordPress HTTP and HTTPS at the first two, then phpMyAdmin, Mailpit, Mailpit's SMTP and the PagBank mock. To pin the block instead, for example when something else on your machine uses that range, set `PAGBANK_PORT_BASE` to its first port (`PAGBANK_PORT_BASE=30000 pnpm worktree:env --force`).

Keep a worktree's `.env` once WordPress is installed, since its URL is stored in the database; `pnpm worktree:env --force` picks new ports.

## Commands

| Command | What it does |
| --- | --- |
| `pnpm dev` | Builds the UI in watch mode |
| `pnpm build` | Type-checks and builds the production assets into `dist/`, and compiles the translations |
| `pnpm lint` | Runs PHPCS and Biome |
| `pnpm lint:fix:core` / `pnpm lint:fix:ui` | Fixes PHP / TypeScript style issues |
| `pnpm analyse` | Runs PHPStan |
| `pnpm test` | Runs PHPUnit (`pnpm test path/to/Test.php` for one file) |
| `pnpm test:mock` | Tests the PagBank mock and the capture scenarios (no Docker) |
| `pnpm test:scripts` | Tests the scripts that find and judge new versions of WordPress and of the other plugins (no Docker) |
| `pnpm test:e2e` | Pays with every method in a browser, against the development site in mock mode (see [End-to-end tests](#end-to-end-tests)) |
| `pnpm test:e2e:package` | The same tests against the zip in `build/` |
| `pnpm pagbank <mock\|sandbox\|status>` | Chooses between the mocked and the real PagBank |
| `pnpm pagbank:capture` | Compares the mock with the real sandbox |
| `pnpm make:pot` | Generates `languages/pagbank-for-woocommerce.pot` (not committed) |
| `pnpm make:translations` | Merges a fresh `.pot` into the pt_BR `.po`, compiles it and lists what still needs translating |
| `pnpm bump <major\|minor\|patch\|X.Y.Z>` | Sets the new version everywhere it is declared and opens its changelog entry |
| `pnpm sync:metadata` | Writes the versions of `plugin.config.json` and `package.json` in every file that repeats them |
| `pnpm check:version` | Checks that those files match, and that the version has its changelog |
| `pnpm export` | Builds the production zip into `build/` and verifies its contents |
| `pnpm wp <command>` | Runs WP-CLI against the development site |
| `pnpm tunnel:url` | Prints the public URL PagBank sends webhooks to |
| `pnpm marketplace <dokan\|wcfm\|off>` | Switches the development site to a marketplace and seeds its test data (see [Marketplace testing](#marketplace-testing)) |
| `pnpm checkout-fields <linknacional\|brazilian-market\|off>` | Switches the development site to a third-party plugin of Brazilian checkout fields |

PHP tooling and Composer run inside Docker, so no local PHP install is needed.

## End-to-end tests

```bash
pnpm exec playwright install chromium   # once
pnpm pagbank mock
pnpm test:e2e                           # everything, in 5 to 15 minutes
pnpm test:e2e --grep "classic checkout" # part of it; --ui opens Playwright's own interface
```

[`e2e/README.md`](e2e/README.md) lists what each test checks and what is not covered yet; update it along with the tests. The tests share one site, so they run one at a time, and they empty the mock's orders and the carts. They refuse to run when the site is not using the mock. The site is in English while they run, and goes back to its language at the end. Traces and screenshots of failures are in `logs/e2e`.

`pnpm test:e2e:package` runs them against the newest zip in `build/`. CI also tests the zip, with the tests split between several jobs, each with its own site.

### New versions of WordPress and of the other plugins

The **New versions** workflow asks WordPress.org every day for new versions of WordPress and WooCommerce (betas and release candidates too) and of Dokan, WCFM and the plugins with checkout fields. It runs the end-to-end tests with each one, keeping everything else on the last version that passed. The tests that fail run again with the new version and with the previous one, and only those that fail just with the new version open an issue, which later pre-releases of the same version comment on.

When the tests fail with the previous version too, the run fails and the version is tested again the next day. The workflow can also be started by hand for chosen versions, such as `woocommerce@11.5.0-beta.1`, by default only showing the issue in the summary of the run. GitHub runs scheduled workflows only from `main`, and turns them off after 60 days without activity in the repository.

To set up a new site with exact versions:

```bash
PAGBANK_VERSIONS="wordpress@7.2 woocommerce@11.5.0-beta.1" pnpm run setup
```

### WordPress.org screenshots

```bash
pnpm pagbank mock && pnpm screenshots   # -g "saved credit" takes only some of them
```

It takes every `wordpress_org_assets/screenshot-*.png` again, in Portuguese, from the running site. Meanwhile the site has another name, language, settings and products, which are restored at the end. Run it when a screen of the plugin changes, look at the images, and keep the captions of `readme.txt` in the same order. The screenshots are in `e2e/wordpress-org.screenshots.ts`.

## Marketplace testing

Split payments (credit card, Pix and boleto) are tested with Dokan or WCFM. `pnpm run setup` installs both and seeds the test data, but leaves them inactive. Pick one:

```bash
pnpm marketplace dokan   # activates dokan-lite, deactivates WCFM, seeds
pnpm marketplace wcfm    # activates wc-frontend-manager + wc-multivendor-marketplace, deactivates Dokan, seeds
pnpm marketplace off     # deactivates both
```

The two marketplaces are never active together; switching deactivates the other one. Every command is safe to rerun. The vendors, customer and products are shared: both marketplaces find a product's vendor from its author, so switching keeps the data and only swaps the vendors' role (`seller` for Dokan, `wcfm_vendor` for WCFM). The seed lives in `scripts/marketplace/seed.php`.

### Logins

| Login / password | Store | PagBank account id (`pagbank_account_id`) |
| --- | --- | --- |
| `vendor1` / `vendor1` | Loja Vendor 1 (`/store/loja-vendor1/`, São Paulo) | `$PAGBANK_VENDOR1_ACCOUNT_ID`, or `ACCO_00000000-0000-0000-0000-000000000001` |
| `vendor2` / `vendor2` | Loja Vendor 2 (`/store/loja-vendor2/`, Rio de Janeiro) | `$PAGBANK_VENDOR2_ACCOUNT_ID`, or `ACCO_00000000-0000-0000-0000-000000000002` |
| `vendor3` / `vendor3` | Loja Vendor 3 (`/store/loja-vendor3/`, Belo Horizonte) | none, so its products cannot be bought |
| `customer` / `customer` | Customer with a full billing address, CPF `529.982.247-25` and cellphone, filled in for the classic and Blocks checkouts | |

E-mails are `<login>@example.com`. Passwords are only set when a user is created. The vendor dashboard is `/dashboard/` with Dokan and `/store-manager/` with WCFM.

### Products

| SKU | Product | Vendor | Price |
| --- | --- | --- | --- |
| `mkt-v1-caneca` | Caneca (Vendor 1), 0.5 kg | vendor1 | R$ 49,90 |
| `mkt-v1-curso` | Curso Online (Vendor 1), virtual | vendor1 | R$ 120,00 |
| `mkt-v1-camiseta` | Camiseta (Vendor 1), variable: P, M, G | vendor1 | R$ 79,90 / 79,90 / 89,90 |
| `mkt-v2-caneca` / `mkt-v2-curso` | Same pair for vendor2 | vendor2 | R$ 49,90 / 120,00 |
| `mkt-v3-caneca` / `mkt-v3-curso` | Same pair for vendor3 | vendor3 | R$ 49,90 / 120,00 |
| `mkt-admin-ecobag` | Ecobag (Loja), 0.2 kg | the store | R$ 30,00 |

Dokan Lite's vendor dashboard only lists simple products, so the variable shirt is edited in wp-admin.

### Commission and shipping

- The store keeps a **10%** commission on the products; the vendor gets 90%. Dokan: `dokan_selling` `commission_type = fixed`, `admin_percentage = 10`, `additional_fee = 0`. WCFM: `wcfm_commission_options` `commission_mode = percent`, `commission_percent = 90` (WCFM stores the vendor's share).
- Vendors receive the full shipping of their items. Dokan: `shipping_fee_recipient = seller` (also tax and shipping tax). WCFM: `get_shipping = yes`.
- Shipping is a R$ 15,00 flat rate in a "Brasil" zone, created only when the store has no zone. Both marketplaces split the cart into one package per vendor plus one for the store's own products, each charged R$ 15,00. WCFM takes the vendor packages' rate from each vendor's own WCFM "Store Shipping" method, which the seed adds to the zone and sets to R$ 15,00.

Expected split for some carts:

| Cart | Total | vendor1 | vendor2 | Store (main account) |
| --- | --- | --- | --- | --- |
| Curso V1 + Curso V2 (no shipping) | R$ 240,00 | R$ 108,00 | R$ 108,00 | R$ 24,00 |
| Caneca V1 + shipping | R$ 64,90 | R$ 59,91 (44,91 + 15,00) | | R$ 4,99 |
| Caneca V1 + Curso V2 + Ecobag (two shipped packages) | R$ 229,90 | R$ 59,91 (44,91 + 15,00) | R$ 108,00 | R$ 61,99 (4,99 + 12,00 + 30,00 + 15,00) |

The seed only fills store settings that are missing: on a store without an address it sets the address, `BR:SP`, BRL and Brazilian price formatting.

### Real sandbox accounts

The sandbox only accepts a split whose receivers are real PagBank accounts, so the placeholder ids only get you as far as the request. Save the ids of two sandbox sellers once in the main checkout's `.env`, next to the PagBank connection, and every worktree can use them:

```bash
PAGBANK_VENDOR1_ACCOUNT_ID=ACCO_...
PAGBANK_VENDOR2_ACCOUNT_ID=ACCO_...
```

```bash
pnpm pagbank sandbox
pnpm marketplace dokan --sandbox   # or wcfm
pnpm pagbank:capture split --sandbox
```

A rerun without `--sandbox` keeps the ids already saved; only a vendor with no id gets the placeholder. vendor3 never gets one. The same variables in the environment win over the file.

Where to find ids:

- Create an application in the [developer portal](https://portaldev.pagbank.com.br/) with an account of your own: the answer has its `account_id`.
- The examples of PagBank's [split documentation](https://developer.pagbank.com.br/reference/divisao-de-pagamento) use accounts that exist in the sandbox. Not all of them do: an id that does not is refused with `INVALID_ID`, and a buyer's with `SELLER_ACCOUNT_REQUIRED`.
- Do not use the vendor's "connect to PagBank" button: in the sandbox it answers the store's own account for any login, and the store cannot be its own vendor.

Buy both vendors' courses and check the order note with what each vendor received, or read the split with `GET /splits/{id}` (the `_pagbank_split_id` meta of the order). The sandbox does not refund: it answers every refund, of a split or not, with an empty HTTP 400.

### Subscriptions

With WooCommerce Subscriptions in `private-plugins/`, `pnpm subscriptions <on|off>` turns it on or off in a store without vendors, which sells `test-sub` (R$ 29,90 per month) and `test-sub-trial` (the same with a 7-day free trial). `pnpm marketplace <dokan|wcfm>` activates it too, and vendor1 gets `mkt-v1-assinatura` and `mkt-v1-assinatura-trial`, with the same prices, and vendor2 gets `mkt-v2-assinatura`; `pnpm marketplace off` deactivates everything.

After updating the copy, `scripts/private-plugins.sh` installs it again in a site that is already set up.

## Project layout

```
src/core/        PHP code (PSR-4, namespace PagBank_WooCommerce\)
src/templates/   PHP templates for checkout, order and e-mails
src/ui/          TypeScript, React and SCSS sources
scripts/         Build, export, seed and Docker wrapper scripts
tests/           PHPUnit tests
e2e/             Playwright tests
docs/            Decisions and references, such as the checkout fields
dev/             Mocked PagBank API and the must-use plugin that diverts the site to it
languages/       pt_BR catalog (.po); the build compiles its .mo and script JSON files
wordpress_org_assets/  Banners, icons and screenshots for WordPress.org
```

## Continuous integration

Every pull request runs [`.github/workflows/ci.yml`](.github/workflows/ci.yml). A pull request only runs the jobs its files can affect (a docs or template change skips the PHP, UI and package jobs; a workflow change runs everything), and **CI result**, the one required check, passes when no job failed:

- PHPCS, PHPStan, and PHPUnit on every supported PHP version
- Biome, TypeScript and the tests of the PagBank mock
- Conventional Commits on every commit and on the PR title (the squash commit on `main`)
- A package build that checks version consistency, fails when the pt_BR catalog misses a string of the current code, and verifies that the zip has every asset the PHP enqueues and nothing from development
- [Plugin Check](https://wordpress.org/plugins/plugin-check/), the WordPress.org review tool, on the built zip: errors fail the job, warnings are annotated
- A smoke test that installs the zip with WooCommerce on the oldest supported stack and on the latest one, both from `plugin.config.json`, with a warning when a newer WordPress or WooCommerce than the declared one is out, then checks that every gateway registers, the storefront and the gateway settings screens render, and the plugin logs no PHP errors. `scripts/smoke-test.sh` runs the same checks against any local wp-env site (on `WP_ENV_PORT`, 8888 by default, or `BASE_URL`)
- The [end-to-end tests](#end-to-end-tests), with the zip installed and PagBank mocked
- The end-to-end tests of WooCommerce Subscriptions, in a job of their own. The plugin comes from the private repository `eliasjnior/woocommerce-subscriptions`, opened by the read-only deploy key in the `WOOCOMMERCE_SUBSCRIPTIONS_DEPLOY_KEY` secret; push a new version to its `main` branch to test with it. Pull requests from forks have no access to secrets and skip the job, which uploads no traces because they would publish files of the plugin

The zip built for each PR is attached to the workflow run, so it can be installed on a test store.

## Releasing

1. Create the `release/X.Y.Z` release branch from `main`, and from it a branch such as `chore/bump-X.Y.Z`. There, run `pnpm bump patch` (or `minor`, `major`, an exact `X.Y.Z`). It updates `package.json` and, as `pnpm sync:metadata` does, `composer.json` and the `composer.lock` hash, the plugin header and `PAGBANK_WOOCOMMERCE_VERSION`, `phpstan-bootstrap.php` and the `Stable tag` in `readme.txt`, and creates `changelog/X.Y.Z.md`.
2. List the changes in that file, one `* ` item per line, and run `pnpm make:translations` if translatable strings changed.
3. Merge that and the release's other pull requests into `release/X.Y.Z`, then open a pull request from `release/X.Y.Z` to `main` and merge it once CI passes.
4. Run the **Release** workflow from `main` (Actions → Release → Run workflow).

The workflow reads the version from `package.json`, reruns CI, tags the commit as `X.Y.Z`, and publishes a GitHub release with the production zip and `changelog/X.Y.Z.md` as notes. The zip carries a build provenance attestation, which `gh attestation verify <zip> --repo <owner>/<repo>` checks.

## Deploying to WordPress.org

Run the **Deploy to WordPress.org** workflow from `main` (Actions → Deploy to WordPress.org → Run workflow), after the release. It:

1. Downloads the GitHub release zip of the version in `package.json` and verifies its provenance attestation. A missing or draft release stops it.
2. Imports the zip into `tags/X.Y.Z` of the plugin's SVN repository. An existing tag is never overwritten.
3. Waits for WordPress.org to publish the zip of that tag, downloads it and compares it with the release.
4. Runs the end-to-end tests with that download.
5. Copies it to `trunk/`, and `wordpress_org_assets/` to `assets/`, in a single commit. WordPress.org serves the version named by `Stable tag` in `trunk/readme.txt`, so stores only get the update at this step.

When a step fails, nothing reached the stores. Use **Re-run failed jobs**, or run the workflow again: it goes on from the existing tag. If the version itself is broken, release the next patch, since the tag stays.

`dry-run` is on by default: the run verifies the release and lists what would change in `trunk/` and `assets/`, but writes nothing. Untick it to deploy.

`assets/` holds what `wordpress_org_assets/` has: banners, icons and screenshots. To replace them between releases, merge the new images into `main` and run the **Update the WordPress.org assets** workflow, which has the same `dry-run`. The captions come from the `readme.txt` of the stable version, so a screenshot added or moved needs a release. Both workflows also delete from SVN what is not in the source folder.

The SVN writes run in the `wordpress-org` environment (Settings → Environments), which must hold the `SVN_USERNAME` and `SVN_PASSWORD` secrets. Restrict it to `main`. If it requires a reviewer, the deploy asks for approval twice: for the tag and for trunk.

## Contributing

Commits follow [Conventional Commits](https://www.conventionalcommits.org/), enforced locally by Husky and commitlint and again in CI.

Branches follow the release flow, enforced by the **Branch name** job:

- Work happens on `<type>/<name>` branches (`feat/pix-refunds`, `fix/boleto-email`, with the Conventional Commits types) and is merged into a `release/X.Y.Z` release branch. Renovate also targets the release branches.
- A `release/X.Y.Z` branch is merged into `main`, with that same version in `package.json`.
- `docs/`, `test/`, `build/`, `ci/` and `chore/` branches can also go straight to `main`, for example to fix the CI between releases, as long as they do not change the plugin: `src/`, `languages/`, `changelog/`, `readme.txt`, the main plugin file or the dependencies. Then bring `main` into the open release branch with a pull request from a `chore/` branch, using a merge commit.

A large change can go up as a [stack of pull requests](https://docs.github.com/en/pull-requests/get-started/stacked-prs-quickstart), each one reviewed on its own diff. With the [`gh stack`](https://github.com/github/gh-stack) extension (`gh extension install github/gh-stack`), base the stack on the release branch, since it defaults to `main`:

```bash
gh stack init --base release/X.Y.Z feat/pix-refunds-api   # bottom layer, targets release/X.Y.Z
gh stack add feat/pix-refunds-ui                    # targets feat/pix-refunds-api
gh stack submit                                     # push and open the stacked PRs
gh stack sync                                       # after a merge: rebase what is left
```

Every layer is a `<type>/<name>` branch and must pass **CI result**, as on the release branch. Merging a pull request also merges the ones below it, and GitHub then retargets the next one to the release branch. Keep a stack in one worktree, because `gh stack` switches between its branches.

`main` and the `release/*` branches are protected: no direct pushes or force pushes, and every pull request needs the CI checks to pass.

## License

GPL-2.0, see the plugin header in `pagbank-for-woocommerce.php`.
