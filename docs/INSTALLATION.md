# Installation

## Table of contents

- [Require the package](#require-the-package)
- [Register the bundles](#register-the-bundles)
- [Flex recipe](#flex-recipe)
- [Trusted proxies](#trusted-proxies)
- [Create the tables](#create-the-tables)
- [Load the vendor ranges](#load-the-vendor-ranges)
- [Schedule the commands](#schedule-the-commands)
- [Start in observe mode](#start-in-observe-mode)

## Require the package

```bash
composer require nowo-tech/ai-guard-bundle
# optional
composer require symfony/messenger    # write decisions from a worker (decisions.transport: messenger)
composer require nowo-tech/ui-kit-bundle nowo-tech/form-kit-bundle symfony/form symfony/security-csrf   # admin pages (ui.enabled)
```

The package depends on `nowo-tech/ai-crawler-catalog` `^0.1` (the crawler data),
`nowo-tech/outbound-url-guard-bundle` (safe downloads of the vendor range feeds), `nowo-tech/transaction-doctrine`
(write units with replay on deadlock) and `twig/extra-bundle` (the blocked page; REQ-TWIG-004).

## Register the bundles

```php
// config/bundles.php
return [
    // ...
    Nowo\OutboundUrlGuardBundle\NowoOutboundUrlGuardBundle::class => ['all' => true],
    Nowo\AiGuardBundle\NowoAiGuardBundle::class => ['all' => true],
];
```

`NowoOutboundUrlGuardBundle` is required while `catalog.outbound.enabled` is true (the default); the container build
fails with a clear message when it is missing.

## Flex recipe

The recipe (`.symfony/recipe/nowo-tech/ai-guard-bundle/0.1`) registers both bundles and copies
`config/packages/nowo_ai_guard.yaml` with every zone commented out: the bundle classifies nothing until you declare a
zone, and a zone observes until you set `mode: enforce`.

## Trusted proxies

The client address is `Request::getClientIp()`. Behind a load balancer or CDN, configure
`framework.trusted_proxies` and `trusted_headers`; otherwise every request comes from the proxy and no crawler can be
verified. The listener logs one warning per process when it sees `X-Forwarded-For` while no trusted proxy is set.
Zones matched by `hosts` also need `framework.trusted_hosts`.

A shared cache in front of the application (reverse proxy, CDN) answers repeated requests without reaching the
guard: a page cached for a human is then served to a crawler too. Keep guarded zones uncacheable by shared caches, or
apply the same policy at the cache.

## Create the tables

```bash
php bin/console doctrine:migrations:diff && php bin/console doctrine:migrations:migrate
# or, in development
php bin/console doctrine:schema:update --force
```

Three tables, prefix `nowo_` by default (`doctrine.table_prefix`):

| Table | Holds | Retention |
| --- | --- | --- |
| `nowo_ai_guard_decision` | Notable decisions (anything that is not a plain allow) and a sample of allows | 30 days |
| `nowo_ai_guard_daily_stat` | Hits per day, zone, tenant, verdict class, operator, purpose, action and would-be action | 400 days |
| `nowo_ai_guard_catalog_state` | Sync history per range source | newest 50 per source |

The mapping is XML by default (`doctrine.mapping: attribute` for attribute mapping) and is registered on the entity
manager named by `doctrine.entity_manager` (the default one otherwise). The entities are read-only; the bundle writes
through DBAL. On MySQL and MariaDB the identifier columns use a binary collation so they compare exactly.

With `decisions.store: none` no table and no Doctrine is needed: decisions only reach events and logs.

Upgrading from 0.1: add the `reference` column and run `nowo:ai-guard:decisions:backfill-reference` once (see
[UPGRADING.md](UPGRADING.md#to-020)).

## Load the vendor ranges

```bash
php bin/console nowo:ai-guard:catalog:sync      # downloads every range feed of the catalog
php bin/console nowo:ai-guard:catalog:status    # ok / degraded per source
```

Until the first sync, a crawler that names itself is only `declared_bot`: a spoof cannot be proven without ranges.
Air-gapped hosts set `catalog.outbound.enabled: false` and import each feed by hand:

```bash
php bin/console nowo:ai-guard:catalog:import https://openai.com/gptbot.json /path/to/gptbot.json
```

When a vendor legitimately expands its ranges beyond `max_change_ratio`, the sync keeps refusing the feed (the
source stays `degraded`). Check the new list against the vendor's page, then accept it on each node:

```bash
php bin/console nowo:ai-guard:catalog:import --accept-change https://openai.com/gptbot.json /path/to/gptbot.json
```

`--accept-change` skips only the change-ratio checks; parsing, the empty check and the /8 or /16 floor still apply.

The accepted ranges live in one file per node (`catalog.snapshot_path`, default `var/ai_guard/ranges.json`). Keep it
on a local file system (workers watch its inode, modification time and size; network file systems may not report
changes reliably) and run the sync on every node. On several pods without a shared volume (Kubernetes), set
`catalog.store: cache` with a shared cache pool instead (0.3): one refresher (one CronJob with
`concurrencyPolicy: Forbid`, a full sync first) writes the ranges and every pod reads them; give the pool a dedicated
Redis database or ACL user without eviction (see [CONFIGURATION.md](CONFIGURATION.md#ranges-shared-across-pods-03)).

## Schedule the commands

```cron
17 3 * * *  php bin/console nowo:ai-guard:catalog:sync
47 3 * * *  php bin/console nowo:ai-guard:purge
```

Exit codes: `0` ok, `1` failure (a source failed, a store is unreadable, the purge skipped a retention it could not
use), `2` invalid input, `75` CONFLICT_001 (a write unit gave up after its replays; run again later). `catalog:status`
exits `1` when a source is degraded or stale: treat it as a warning for monitoring, not as a liveness or readiness probe
(the guard keeps working on the previous ranges).

## Start in observe mode

Declare zones with `mode: observe`, look at `nowo_ai_guard_daily_stat` and the `would_action` column of the decision
rows for a few days, then switch the zones you trust to `mode: enforce`. See [CONFIGURATION.md](CONFIGURATION.md).
