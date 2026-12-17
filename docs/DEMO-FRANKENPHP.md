# Demo with FrankenPHP

## Table of contents

- [Demos](#demos)
- [Start](#start)
- [Try it](#try-it)
- [End-to-end tests](#end-to-end-tests)
- [Stop](#stop)

## Demos

| Demo | Symfony | URL |
| --- | --- | --- |
| `demo/symfony8` | 8.1 | http://localhost:8291 |
| `demo/symfony7` | 7.4 | http://localhost:8290 |

Both run FrankenPHP in worker mode with the kernel kept alive, MySQL 8.4, the bundle from the repository (path
repository) and the same configuration: zones `docs` (enforce, HTML 403), `api` (enforce, JSON 403), `app`
(observe, dry-run block rule) and `default` (observe). Outbound downloads are off: the entrypoint creates the schema
and imports sample GPTBot ranges made of documentation networks, so a GPTBot User-Agent from your machine is
`spoofed_bot`.

Pages: `/` (zones and the current verdict), `/docs/{page}`, `/app/dashboard`, `/api/ping`, `/decisions` (latest rows
and daily totals), `/health`.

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
