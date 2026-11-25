# Test environment scripts

Docker Compose environment for WordPress, WooCommerce, MariaDB, and PHPUnit.
Supports rootful and rootless Docker; `setup-env.sh` creates the matching `.env`.

## Rootful vs rootless

| | Rootful | Rootless |
|---|---|---|
| Docker commands | `sudo` unless you are in the `docker` group | no `sudo` |
| Dev site | `http://localhost` | `http://localhost:8090` |

## Scripts

| Path | Purpose |
|---|---|
| `setup-env.sh` | Creates `.env` and the persistence directories. `provision.sh` runs it; `npm run env:setup` runs only this. |
| `provision.sh` | Runs host prep and `composer install`, starts the stack, installs WordPress + WooCommerce + Storefront, and optionally sets up the test shop. |
| `setup-test-shop.sh` | Configures store settings, selling countries, shipping, payment, sample products, a classic checkout page, and the Postcode.eu plugin. |

## First-time setup

```sh
bin/provision.sh          # rootless, or rootful with docker-group membership
sudo bin/provision.sh     # rootful without docker-group membership
```

It asks whether to set up the test shop; answer `y` or press Enter to skip.
Set `SETUP_SHOP=1` or `SETUP_SHOP=0` to answer up front (use `sudo -E` under `sudo`).

## Set up the test shop

`provision.sh` offers this at the end. To run it separately (stack running):

```sh
npm run env:setup-shop                                             # rootless, or rootful with docker-group membership
sudo docker compose run --rm -i tests bash bin/setup-test-shop.sh  # rootful without docker-group membership
```

It prompts silently for the Postcode.eu API key and secret; Enter keeps the current values.
Safe to re-run: products are matched by SKU, the classic checkout page by slug, and existing
plugin settings are preserved. Set `POSTCODE_API_KEY` and `POSTCODE_API_SECRET` to skip the prompts.
With credentials set, it checks the account with the API and prints the resulting status.

## Run tests

`provision.sh` installs the Composer dependencies. If `vendor/` is missing:

```sh
docker compose run --rm composer install        # rootless, or rootful with docker-group membership
sudo docker compose run --rm composer install   # rootful without docker-group membership
```

Then:

```sh
npm run test:php           # PHP 8.5 (default)
npm run test:php:8.1       # PHP 8.1
npm run test:php:8.5       # PHP 8.5
npm run test:php:matrix    # 8.1 then 8.5
```

Without npm (rootful without docker group; do not use `sudo npm …`):

```sh
sudo docker compose run --rm tests
sudo env PHP_VERSION=8.1 docker compose run --rm tests
```

## Stop / clean

```sh
docker compose stop                      # or: sudo docker compose stop
docker compose down -v --remove-orphans  # containers, volumes, network
```

`down -v` keeps `WP_ENV_DIR`. Under rootless it also removes the `vendor` volume, so run `composer install` again before testing.

## Variables

| Variable | Default | Purpose |
|---|---|---|
| `WP_ENV_DIR` | `~/.local/share/postcode-eu-address-validation` | WordPress core + database storage |
| `WP_PORT` | `80` (`8090` rootless) | dev-site port |
| `SETUP_SHOP` | unset (asks) | `1` sets up the test shop during provisioning, `0` skips it |
| `POSTCODE_API_KEY` / `POSTCODE_API_SECRET` | unset (prompts) | skip the API credential prompts |
| `PHP_VERSION` | `8.5` | test-runner PHP (e.g. `8.1`) |

## Troubleshooting

- Start over: `docker compose down -v --remove-orphans`, remove the `WP_ENV_DIR` directory and `.env`, then run `bin/provision.sh`.
- `provision.sh` prints recent `db` logs when the stack is not ready.
