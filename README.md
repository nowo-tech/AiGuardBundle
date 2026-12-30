# AI Guard Bundle

[![CI](https://github.com/nowo-tech/AiGuardBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/AiGuardBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/ai-guard-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/ai-guard-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/ai-guard-bundle.svg)](https://packagist.org/packages/nowo-tech/ai-guard-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/AiGuardBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/AiGuardBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Install it from [Packagist](https://packagist.org/packages/nowo-tech/ai-guard-bundle) and give it a star on [GitHub](https://github.com/nowo-tech/AiGuardBundle): it helps us maintain and improve the project.

**See and control AI crawler traffic in Symfony.** The bundle classifies every request of the zones you declare:
a crawler that names itself and comes from its operator's published address ranges is **verified**; one that names
itself from anywhere else is **spoofed**; one whose operator publishes no ranges is **declared**; anything else is
scored from evidence. A policy per zone then allows, logs or blocks, starting in **observe** mode so you can look
before you enforce. Decisions are kept as privacy-preserving rows and daily aggregates.

- Crawler data comes from [nowo-tech/ai-crawler-catalog](https://github.com/nowo-tech/ai-crawler-catalog)
  (User-Agent and robots.txt tokens, operators, purposes, range feeds). Vendor ranges are refreshed by a daily
  command through [OutboundUrlGuard](https://github.com/nowo-tech/OutboundUrlGuardBundle), or imported by hand on
  air-gapped hosts.
- The request path never queries a database, never calls the network and never takes a lock: a compiled snapshot
  of the catalog and ranges stays in memory and is re-checked by file stamp.
- Decisions are written after the response (`kernel.terminate`) or dispatched to your Messenger transport; nothing
  is buffered between requests.
- **Standard Symfony by default, DDD / hexagonal opt-in:** zones and rules in YAML, `#[AiGuardZone]` on
  controllers, optional host ports for runtime settings, tenants and per-tenant policy. The bundle's tables are mapped
  read-only (XML or attributes, any entity manager) and written through DBAL.

> 📋 **Compatible with Symfony 7.4, 8.0 and 8.1** · PHP 8.2+ (Symfony 8.x requires PHP 8.4+)

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**: it keeps no request state in services and is tested with one
kernel serving thousands of requests of several tenants while the ranges change.

## Features

- **Verdicts:** `verified_bot`, `spoofed_bot`, `declared_bot`, `attributed_agent`, `suspected_automation`,
  `unknown`, with operator, catalog entry, purpose (training, search, user fetch, archive…), confidence band and
  evidence codes.
- **Zones:** by path pattern, route-name glob, host glob or `#[AiGuardZone('id')]` on a controller class or method;
  exempt paths; one default zone (off unless you configure it).
- **Policy:** ordered rules per zone (`when` class / purpose / band / operator / operator group / entry / verified /
  method / tenant → `allow`, `log`, `challenge` or `block`, optionally `dry_run`); an allowlist (operators,
  operator groups — search engines by default —, purposes, CIDRs) that never covers a spoofed crawler; evidence alone
  never blocks (signed-in user conditions arrive with the identity stage, 0.4).
- **Modes:** `off`, `observe` (log what would happen) and `enforce`, globally and per zone; a tenant can only lower
  the mode.
- **Blocked responses:** 403 HTML page (overridable Twig template, 10 locales) or `application/problem+json` with
  code `AIG_001` (policy) or `AIG_002` (fail-closed zone), always `no-store`.
- **Challenge (0.2, opt-in per zone):** a proof-of-work interstitial (AltchaTypeBundle) instead of a block for
  evidence-only verdicts; a stateless signed pass cookie bound to the client network, the browser and the zones
  (30 minutes), a rate-limited verify endpoint, never for verified bots.
- **Appeals (0.2, opt-in):** the 403 and challenge pages link to a signed form carrying the decision reference
  (proof of work, rate limits, plain-text message, optional contact e-mail off by default); instance admins approve or
  reject in the admin pages, an approval can add an allow entry; `nowo:ai-guard:personal-data` for data subject
  requests.
- **Storage:** decision rows (30 days by default) for notable decisions, daily aggregates (400 days) for every
  decision, sync history; `nowo:ai-guard:purge` for retention. Or `store: none` for events and logs only.
- **Privacy:** the client address is never stored: only a keyed hash of its /24 or /48 prefix with a monthly key, a
  User-Agent hash and, for bot classes only, a 256-byte User-Agent excerpt.
- **Extensible:** your own evidence detectors (`#[AsAiGuardDetector]`), events `AiTrafficClassified`,
  `AiPolicyEnforced`, `AiChallengeIssued`, `AiChallengePassed`, `AiAppealSubmitted`, `AiAppealResolved`,
  `AiCatalogUpdated`, `AiCatalogSyncFailed`.
- **Admin pages (0.2, opt-in):** overview of the last 7 / 30 days, decision search by the 403 reference, decision
  details, catalog status; UiKit / FormKit, house access pattern (roles, checker port, access event with the tenant).
- **Console:** `nowo:ai-guard:catalog:sync`, `catalog:import`, `catalog:status`, `classify`, `purge`,
  `decisions:backfill-reference`, `personal-data`.

## Installation

```bash
composer require nowo-tech/ai-guard-bundle
```

Register `Nowo\OutboundUrlGuardBundle\NowoOutboundUrlGuardBundle` and `Nowo\AiGuardBundle\NowoAiGuardBundle` (Flex
does it), create the tables (`doctrine:migrations:diff` or `doctrine:schema:update`), then schedule
`nowo:ai-guard:catalog:sync` daily. See [docs/INSTALLATION.md](docs/INSTALLATION.md).

## Requirements

- PHP 8.2+, Symfony 7.4 / 8.0 / 8.1+ (Symfony 8 needs PHP 8.4+).
- Doctrine DBAL 4 and ORM 3 with DoctrineBundle (unless `decisions.store: none`).
- MySQL 8.4+, MariaDB 11.4+, PostgreSQL (tested on 17) or SQLite.
- `nowo-tech/outbound-url-guard-bundle` (vendor range downloads), `nowo-tech/ai-crawler-catalog` (data).
- Trusted proxies configured when the application runs behind a proxy (the client address comes from
  `Request::getClientIp()`).

## Configuration

```yaml
# config/packages/nowo_ai_guard.yaml
nowo_ai_guard:
    mode: enforce                 # global ceiling; zones start in observe
    exempt_paths: ['^/health$']
    zones:
        docs:
            match: { paths: ['^/docs(/|$)'] }
            mode: enforce
            rules:
                - { when: { class: spoofed_bot }, action: block }
                - { when: { purpose: training }, action: block }
        app:
            match: { route_globs: ['app_*'] }
            mode: observe
```

Every key, default and runtime setting is listed in [docs/CONFIGURATION.md](docs/CONFIGURATION.md).

## Usage

```php
use Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute\AiGuardZone;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;

#[AiGuardZone('docs')]
final class HelpController
{
    public function show(Request $request): Response
    {
        $verdict = $request->attributes->get(AiGuardListener::VERDICT_ATTRIBUTE); // Verdict or null
        // ...
    }
}
```

```bash
php bin/console nowo:ai-guard:classify --ua 'GPTBot/1.3' --ip 192.0.2.8 --path /docs/intro
```

More in [docs/USAGE.md](docs/USAGE.md) (standard and DDD hosts, tenants, detectors, events, Messenger).

## Demo

`demo/symfony8` (Symfony 8.1, http://localhost:8291) and `demo/symfony7` (Symfony 7.4, http://localhost:8290):
FrankenPHP worker mode, MySQL 8.4, three zones (`docs` enforced, `api` JSON, `app` observed), sample ranges imported
at start, and a `/decisions` page with the stored rows and daily totals. `make -C demo up-symfony8`, then
`curl -A 'GPTBot/1.3' http://localhost:8291/docs/intro` and `make test-e2e`. See
[docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)
- [Roadmap](docs/ROADMAP.md)

### Additional documentation

- [Detection and the catalog](docs/DETECTION.md)
- [Templates and overrides](docs/TEMPLATES.md)
- [Architecture](docs/ARCHITECTURE.md)
- [Concurrency](docs/CONCURRENCY.md)
- [FrankenPHP worker audit](docs/FRANKENPHP-WORKER-AUDIT.md)
- [Privacy](docs/PRIVACY.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [GitHub Actions CI](docs/GITHUB_CI.md)
- [PSR evaluation](docs/PSR.md)

## Tests and coverage

- Unit, integration and database suites (PHPUnit): the classifier and every verdict step, the policy evaluator, the
  range parser and plausibility gate, the sync, the HTTP edge through a real kernel (zones, exempt paths, 403 pages,
  terminate writes, Messenger), the console commands, the container of a standard and a DDD host, and a worker test
  (one kernel, 5 000 requests, two tenants and none, ranges swapped mid-run, flat memory). The database suite runs on
  SQLite and, in CI, on MySQL 8.4, MariaDB 11.4 and PostgreSQL 17, including four concurrent writers on one
  aggregate key.
- Coverage:
  - PHP: 100%
  - TS/JS: N/A
  - Python: N/A

## License

MIT. See [LICENSE](LICENSE).

## Author

Created by [Héctor Franco Aceituno](https://github.com/HecFranco) at [Nowo.tech](https://nowo.tech).
