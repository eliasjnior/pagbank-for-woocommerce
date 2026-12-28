# PagBank for WooCommerce

WordPress plugin that adds PagBank payments to WooCommerce: credit card, debit card, Pix, boleto, Pay with PagBank, Checkout PagBank, Google Pay and Apple Pay, on both the classic and the Blocks checkout.

This README covers development. The store-facing description, installation guide and changelog live in [`readme.txt`](readme.txt), which is what WordPress.org publishes.

## Features

- Transparent checkout for every payment method, on classic (shortcode) and Blocks checkout
- Card tokenization, saved cards, installments and 3D Secure authentication
- Pix QR codes and boleto bank slips on the order page and in customer e-mails
- Full and partial refunds from the order screen
- Order status kept in sync through PagBank webhooks
- WooCommerce Subscriptions renewals
- Split payments for Dokan and WCFM marketplaces
- Brazilian checkout fields (CPF/CNPJ, number, neighborhood, cellphone) that defer to Brazilian Market on WooCommerce or LinkNacional's Calculadora de Frete when they are active

## Requirements

| | Version |
| --- | --- |
| PHP | 8.1 to 8.3 |
| WordPress | 6.7+ |
| WooCommerce | 9.9+ |

Development also needs Docker, Node 24 and pnpm (the version is pinned in `package.json`).

## Getting started

```bash
pnpm install
pnpm run setup
```

`pnpm run setup` installs the dependencies, starts the Docker stack, builds the assets and installs WordPress with WooCommerce and Storefront as a Brazilian store in BRL with the plugin active: WooCommerce's sample products, the shop as the home page, the Blocks checkout at `/checkout/` and the shortcode one at `/legacy-checkout/`, both without a sidebar. Brazilian Market and LinkNacional's Brazilian checkout fields plugins are installed but inactive, so the plugin's own fields are the ones in use; activate one to test the interop. The site runs in development mode: `WP_DEBUG` and `SCRIPT_DEBUG` on, errors shown and logged to `logs/debug.log`. The setup is safe to run again. Use `pnpm run setup`, not `pnpm setup`, which is a built-in pnpm command.

| Service | URL |
| --- | --- |
| WordPress | http://wordpress.localhost (user `wordpress`, password `wordpress`) |
| phpMyAdmin | http://localhost:8081 |
| Mailpit | http://localhost:8025 (every e-mail the site sends) |

The repository is mounted as `wp-content/plugins/pagbank-for-woocommerce`, so PHP changes apply on reload. HTTPS is served on port 443 with a self-signed certificate unless you place your own `.crt` and `.key` in `certs/`. The WordPress image is built from `docker/wordpress/`, with WP-CLI inside it and no Xdebug.

### PagBank connection

Connect the plugin to PagBank once on the main checkout, then save the connection to its `.env` (gitignored):

```bash
pnpm pagbank:save-credentials
```

Every setup, in any worktree, loads the sandbox and production connections from there, so no worktree needs a new OAuth. A new site starts with every PagBank gateway enabled on sandbox, even when production is connected too. Run the command again whenever you reconnect.

### PagBank webhooks

The stack gets a public HTTPS address for PagBank's notifications from a [Cloudflare quick tunnel](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/do-more-with-tunnels/trycloudflare/), with no account needed. The tunnel only reaches a Caddy proxy (`docker/webhook-tunnel/Caddyfile`) that forwards `POST /wc-api/pagbank_woocommerce_handler` to WordPress and answers 404 to everything else, so the admin and the rest of the site stay private. The address changes on every start; the `webhook-url` service writes it to `PAGBANK_WEBHOOK_SITE_URL` in `wp-config.php` and removes it when the tunnel stops, so new orders always carry a live notification URL.

```bash
pnpm tunnel:url                                     # current webhook URL; the setup prints it too
docker compose logs -f webhook-proxy                # every request that came through the tunnel
PAGBANK_WEBHOOK_TUNNEL=0 docker compose up -d       # run without the tunnel (or set it in .env)
```

What the plugin did with each webhook is logged under the `pagbank_webhook` source in WooCommerce > Status > Logs. Quick tunnels have no uptime guarantee, so an order created before a restart keeps the old, dead URL.

### Parallel worktrees

Each git worktree runs its own stack, with its own WordPress in `wp/`, database volume and ports, so several branches (or several AI agents) work at once without touching each other. `pnpm worktree:env`, which the setup runs first, reserves a free slot of host ports and writes them to the worktree's `.env`. WordPress is then served at `http://wordpress-<worktree>.localhost:<port>`; phpMyAdmin and Mailpit are on `localhost` at the ports in `.env`. The main checkout reserves nothing and keeps the URLs above.

A worktree's stack only runs when you start it, so idle worktrees cost nothing:

```bash
pnpm run setup        # first time: installs and configures the site, then leaves the stack running
docker compose stop   # done for now
docker compose up -d  # back to work, same ports and data
```

With [Worktrunk](https://worktrunk.dev), `.config/wt.toml` prepares each worktree:

- `wt switch --create feat/my-branch` copies `node_modules/`, `vendor/` and `certs/` from the main checkout (`.worktreeinclude`) and reserves the ports; it starts nothing
- `wt list` shows each worktree's WordPress URL in its `url` column, dimmed while the stack is stopped
- `wt links` lists every worktree's WordPress, phpMyAdmin and Mailpit links and its webhook URL
- `wt remove` stops the stack and deletes its database volume, `wp/` and `logs/`

The WordPress container runs as `www-data` remapped to the UID and GID of the host user who owns the checkout, so `wp/`, `logs/` and the WP-CLI cache stay writable and deletable from the host; on start it also hands over what an older stack left owned by `www-data` (33) or `root`. `scripts/worktree-remove.sh` stops the stack, drops its database volume and deletes both folders, through a throwaway container when a plain `rm` is denied. Worktrunk's `pre-remove` and Orca's `archive` hook (`orca.yaml`) run it; with anything else, run it before deleting the worktree.

Approve the project commands once with `wt config approvals add`, so worktrees created without a terminal, such as by an AI agent, run them too. Without Worktrunk, run `pnpm install` in the new worktree; `pnpm run setup` reserves the ports itself.

Each worktree gets a block of ten ports from 20010 to 20999, starting at a slot derived from its path and moving on when those ports are busy or taken by another worktree: WordPress HTTP and HTTPS at the first two, then phpMyAdmin, Mailpit and Mailpit's SMTP. To pin the block instead, for example when something else on your machine uses that range, set `PAGBANK_PORT_BASE` to its first port (`PAGBANK_PORT_BASE=30000 pnpm worktree:env --force`).

Orca runs `scripts/worktree-setup.sh` instead (`orca.yaml`), which does the same preparation and then installs whatever the branch changed in `package.json` or `composer.json`. It starts no stack either: run `pnpm run setup` when you need WordPress.

If the [CodeGraph](https://www.npmjs.com/package/@colbymchenry/codegraph) CLI is installed, both also build the new worktree's own code index in `.codegraph/` (`scripts/worktree-codegraph.sh`); without it that step does nothing.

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
| `pnpm make:pot` | Generates `languages/pagbank-for-woocommerce.pot` (not committed) |
| `pnpm make:translations` | Merges a fresh `.pot` into the pt_BR `.po`, compiles it and lists what still needs translating |
| `pnpm bump <major\|minor\|patch\|X.Y.Z>` | Sets the new version everywhere it is declared and opens its changelog entry |
| `pnpm check:version` | Checks that every version declaration matches `package.json` |
| `pnpm export` | Builds the production zip into `build/` and verifies its contents |
| `pnpm wp <command>` | Runs WP-CLI against the development site |
| `pnpm tunnel:url` | Prints the public URL PagBank sends webhooks to |

PHP tooling and Composer run inside Docker, so no local PHP install is needed.

## Project layout

```
src/core/        PHP code (PSR-4, namespace PagBank_WooCommerce\)
src/templates/   PHP templates for checkout, order and e-mails
src/ui/          TypeScript, React and SCSS sources
scripts/         Build, export and Docker wrapper scripts
tests/           PHPUnit tests
languages/       pt_BR catalog (.po); the build compiles its .mo and script JSON files
wordpress_org_assets/  Banners, icons and screenshots for WordPress.org
```

## Continuous integration

Every pull request runs [`.github/workflows/ci.yml`](.github/workflows/ci.yml). A pull request only runs the jobs its files can affect (a docs or template change skips the PHP, UI and package jobs; a workflow change runs everything), and **CI result**, the one required check, passes when no job failed:

- PHPCS, PHPStan, and PHPUnit on PHP 8.1 to 8.3
- Biome and TypeScript
- Conventional Commits on every commit and on the PR title (the squash commit on `main`)
- A package build that checks version consistency, fails when the pt_BR catalog misses a string of the current code, and verifies that the zip has every asset the PHP enqueues and nothing from development
- [Plugin Check](https://wordpress.org/plugins/plugin-check/), the WordPress.org review tool, on the built zip: errors fail the job, warnings are annotated
- A smoke test that installs the zip with WooCommerce on the oldest supported stack (PHP 8.1, WordPress 6.7, WooCommerce 9.9) and on the latest one, then checks that every gateway registers, the storefront and the gateway settings screens render, and the plugin logs no PHP errors. `scripts/smoke-test.sh` runs the same checks against any local wp-env site (on `WP_ENV_PORT`, 8888 by default, or `BASE_URL`)

The zip built for each PR is attached to the workflow run, so it can be installed on a test store.

## Releasing

1. Create the `vX.Y.Z` release branch from `main`, and from it a branch such as `chore/bump-X.Y.Z`. There, run `pnpm bump patch` (or `minor`, `major`, an exact `X.Y.Z`). It updates `package.json`, `composer.json` and the `composer.lock` hash, the plugin header and `PAGBANK_WOOCOMMERCE_VERSION`, `phpstan-bootstrap.php` and the `Stable tag` in `readme.txt`, and adds the `= X.Y.Z - YYYY-MM-DD =` changelog heading.
2. List the changes under that heading in `readme.txt`, and run `pnpm make:translations` if translatable strings changed.
3. Merge that and the release's other pull requests into `vX.Y.Z`, then open a pull request from `vX.Y.Z` to `main` and merge it once CI passes.
4. Run the **Release** workflow from `main` (Actions → Release → Run workflow).

The workflow reads the version from `package.json`, reruns CI, tags the commit as `X.Y.Z`, and publishes a GitHub release with the production zip and the changelog entry as notes. The zip carries a build provenance attestation, which `gh attestation verify <zip> --repo <owner>/<repo>` checks.

## Deploying to WordPress.org

Run the **Deploy to WordPress.org** workflow (Actions → Deploy to WordPress.org → Run workflow) from the ref whose `package.json` holds the version to ship. It downloads that version's GitHub release zip, verifies its provenance attestation, and imports it into `tags/X.Y.Z` of the plugin's SVN repository. It refuses when the release is missing or still a draft, and when the SVN tag already exists. `trunk/` and `assets/` are never touched.

`dry-run` is on by default: the run does every check and lists the files it would import, but writes nothing. Untick it to deploy. The SVN write runs in the `wordpress-org` environment, which holds the `SVN_USERNAME` and `SVN_PASSWORD` secrets and can require a reviewer's approval.

WordPress.org serves the version named by `Stable tag` in `trunk/readme.txt`, so a new tag is not the default download until trunk is updated to point at it.

## Contributing

Commits follow [Conventional Commits](https://www.conventionalcommits.org/), enforced locally by Husky and commitlint and again in CI.

Branches follow the release flow, enforced by the **Branch name** job:

- Work happens on `<type>/<name>` branches (`feat/pix-refunds`, `fix/boleto-email`, with the Conventional Commits types) and is merged into a `vX.Y.Z` release branch. Renovate also targets the release branches.
- Only a `vX.Y.Z` branch is merged into `main`.

A large change can go up as a [stack of pull requests](https://docs.github.com/en/pull-requests/get-started/stacked-prs-quickstart), each one reviewed on its own diff. With the [`gh stack`](https://github.com/github/gh-stack) extension (`gh extension install github/gh-stack`), base the stack on the release branch, since it defaults to `main`:

```bash
gh stack init --base vX.Y.Z feat/pix-refunds-api   # bottom layer, targets vX.Y.Z
gh stack add feat/pix-refunds-ui                    # targets feat/pix-refunds-api
gh stack submit                                     # push and open the stacked PRs
gh stack sync                                       # after a merge: rebase what is left
```

Every layer is a `<type>/<name>` branch and must pass **CI result**, as on the release branch. Merging a pull request also merges the ones below it, and GitHub then retargets the next one to the release branch. Keep a stack in one worktree, because `gh stack` switches between its branches.

`main` and the `vX.Y.Z` branches are protected: no direct pushes or force pushes, and every pull request needs the CI checks to pass.

## License

GPL-2.0, see the plugin header in `pagbank-for-woocommerce.php`.
