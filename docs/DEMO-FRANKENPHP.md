# Demo with FrankenPHP

## Table of contents

- [Demos](#demos)
- [PHP version](#php-version)
- [Runtime mode](#runtime-mode)
- [Start](#start)
- [Try it](#try-it)
- [End-to-end tests](#end-to-end-tests)
- [Stop](#stop)

## Demos

| Demo | Symfony | URL |
| --- | --- | --- |
| `demo/symfony8` | 8.1 | http://localhost:8291 |
| `demo/symfony7` | 7.4 | http://localhost:8290 |

Both run FrankenPHP in worker mode by default ([Runtime mode](#runtime-mode)) with the kernel kept alive, MySQL 8.4,
the bundle from the repository (path repository) and the same configuration: zones `docs` (enforce, HTML 403), `api`
(enforce, JSON 403), `app`
(observe, dry-run block rule) and `default` (observe). Outbound downloads are off: the entrypoint creates the schema
and imports sample GPTBot ranges made of documentation networks, so a GPTBot User-Agent from your machine is
`spoofed_bot`.

Pages: `/` (zones and the current verdict), `/docs/{page}`, `/app/dashboard`, `/api/ping`, `/decisions` (latest rows
and daily totals), `/health`.

## PHP version

Both demos run PHP 8.5: `dunglas/frankenphp:1-php8.5-alpine` in `demo/<name>/Dockerfile`. The rule is the newest PHP version
that has a stable official FrankenPHP image and that the demo's `composer.json` allows (`>=8.4,<8.6`). For a new version,
change the image tag and the constraint together, update the lock file and rebuild (`docker compose build --pull`).

The bundle itself supports more versions than the demos run: see `require.php` in its `composer.json`. CI tests them.

## Runtime mode

`FRANKENPHP_MODE` in `demo/<name>/.env` selects how FrankenPHP serves the demo:

| Value | Caddyfile | Behaviour |
| --- | --- | --- |
| `worker` (default) | `docker/frankenphp/Caddyfile` | The kernel boots once and serves many requests, without a reset |
| `classic` | `docker/frankenphp/Caddyfile.dev` | One boot per request, like PHP-FPM |

Compose passes the value to the container and the entrypoint picks the Caddyfile. The first lines of the log say which one
runs (`FrankenPHP mode: worker`); any other value stops the container with an error. To change it, edit `.env` and
recreate the container:

```bash
cd demo/symfony8
docker compose up -d      # recreates the container, because its environment changed
docker compose logs php | grep 'FrankenPHP mode'
```

No image build is needed. `docker compose restart` is not enough: it keeps the old environment.

## Start

```bash
make -C demo up-symfony8        # or up-symfony7
make -C demo/symfony8 setup     # install + schema (first run)
```

## Try it

```bash
curl -i http://localhost:8291/docs/intro                          # 200
curl -i -A 'Mozilla/5.0 (compatible; GPTBot/1.3)' http://localhost:8291/docs/intro   # 403, AIG_001
curl -i -A 'GPTBot/1.3' http://localhost:8291/api/ping            # 403 application/problem+json
curl -i -A 'GPTBot/1.3' http://localhost:8291/app/dashboard       # 200, recorded as "would block"
```

Then open http://localhost:8291/decisions.

## End-to-end tests

```bash
make test-e2e      # Playwright against demo/symfony8 (2 workers)
make demo-smoke    # boots each demo in turn and checks HTTP 200
```

## Stop

```bash
make -C demo down-symfony8
```
