# Spec-driven development

This document is the single entry point for **what AiGuardBundle guarantees**, **how it is proven** and **which
`REQ-*` anchors** the Makefile and CI carry. There is no separate executable spec language: **PHPUnit**, **PHPStan**
and **Deptrac** are the normative proof alongside the prose.

## Table of contents

- [Layers kept in sync](#layers-kept-in-sync)
- [User stories](#user-stories)
- [Bundle functional scope](#bundle-functional-scope)
- [Validating the functional spec](#validating-the-functional-spec)
- [Requirement identifiers](#requirement-identifiers)
- [Contributor workflow](#contributor-workflow)
- [Relationship to Engram](#relationship-to-engram)
- [GitHub Spec Kit](#github-spec-kit)
- [See also](#see-also)

## Layers kept in sync

| Layer | Role | Where |
| --- | --- | --- |
| Design contract | Accepted design (v0.1, 2026-12-17): verdict model, policy, catalog and sync, storage, privacy, worker design, slices; kept with the maintainers, summarised in the baseline spec | [`specs/001-baseline/spec.md`](../specs/001-baseline/spec.md) |
| GitHub Spec Kit baseline | Feature spec (user scenarios, `FR-*`, `SC-*`, non-goals) and the 100 % code inventory of `src/` | [`specs/001-baseline/spec.md`](../specs/001-baseline/spec.md), [`specs/001-baseline/code-inventory.md`](../specs/001-baseline/code-inventory.md), manual in [SPEC-KIT.md](SPEC-KIT.md) |
| Product behaviour | What integrating applications may rely on | [USAGE.md](USAGE.md), [CONFIGURATION.md](CONFIGURATION.md), [INSTALLATION.md](INSTALLATION.md), [DETECTION.md](DETECTION.md), [SECURITY.md](SECURITY.md), [PRIVACY.md](PRIVACY.md) |
| Traceability anchors | Stable `REQ-*` ids in the Makefile and CI, so PRs and issues can cite tooling behaviour | [Requirement identifiers](#requirement-identifiers) |
| Change management | Consumer-facing deltas | [CHANGELOG.md](CHANGELOG.md), [UPGRADING.md](UPGRADING.md), [RELEASE.md](RELEASE.md) |

Every change that adds, moves or removes a source file updates the baseline spec, the code inventory and the integrator
docs in the same pull request.

## User stories

| ID | Story | Scope | Integrator docs |
| --- | --- | --- | --- |
| US-01 | **As a** site owner, **I want** to see which AI crawlers reach which parts of my application, and for what purpose, **so that** I decide with data. | Classification, aggregates, observe mode | [USAGE.md](USAGE.md#reading-the-stored-data) |
| US-02 | **As a** site owner, **I want** to block training crawlers and impostors on chosen zones while search engines keep access **so that** my content is used on my terms. | Zones, rules, allowlist, enforce | [CONFIGURATION.md](CONFIGURATION.md#rules) |
| US-03 | **As an** operator, **I want** a crawler's claim checked against its operator's published ranges, kept current daily **so that** a copied User-Agent gets no privilege. | Catalog, sync, verdict steps | [DETECTION.md](DETECTION.md) |
| US-04 | **As a** platform maintainer, **I want** the guard to add no query, network call or lock to requests and to fail open **so that** it never slows down or breaks the site. | Snapshot, terminate writes, fail-open | [ARCHITECTURE.md](ARCHITECTURE.md), [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md) |
| US-05 | **As a** data protection officer, **I want** no client address stored and short retention **so that** the records are proportionate. | Prefix hash, retention, purge | [PRIVACY.md](PRIVACY.md) |
| US-06 | **As a** multi-tenant host, **I want** each organisation to set its own AI-crawler policy within instance bounds **so that** tenants choose without weakening spoof protection. | Tenant ports and bounds | [USAGE.md](USAGE.md#tenants) |
| US-07 | **As an** integrator, **I want** events, detectors and Messenger delivery **so that** the guard fits my audit, metrics and async setup. | Events, detectors, Messenger sink | [USAGE.md](USAGE.md#events) |
| US-08 | **As an** admin, **I want** pages to review decisions and change the policy **so that** I act without console access. | Admin pages, access, audit | [CONFIGURATION.md](CONFIGURATION.md#admin-pages) |
| US-09 | **As an** admin, **I want** expiring allow entries **so that** a wrongly stopped visitor gets through. | Database allow entries | [CONFIGURATION.md](CONFIGURATION.md#database-allow-entries) |
| US-10 | **As a** site owner, **I want** a proof-of-work challenge instead of a block **so that** people can continue. | Challenge and pass | [CONFIGURATION.md](CONFIGURATION.md#challenge) |
| US-11 | **As a** visitor, **I want** to appeal a decision **so that** a person reviews it. | Appeals, personal data | [CONFIGURATION.md](CONFIGURATION.md#appeals) |
| US-12 | **As an** operator, **I want** reverse-DNS verification **so that** operators without range feeds can be verified. | Reverse DNS | [CONFIGURATION.md](CONFIGURATION.md#reverse-dns) |

## Bundle functional scope

**Goal:** identify AI crawler traffic per zone with verifiable evidence and apply a policy (allow, log, block),
observing first, without cost on the request path and without storing client addresses.

**In scope (0.3.0):** catalog-based classification with range verification, opt-in reverse DNS and evidence scoring,
zones and rules, allowlist and database allow entries, modes and dry run, tenant bounds, 403 responses, the
proof-of-work challenge, appeals and personal data operations, range sync and import (file or shared cache store),
decision rows and aggregates, retention, admin pages and simulator, runtime settings, audit trail, events, detectors,
Messenger delivery, console, translations.

**Explicit non-goals (0.3.0):** `throttle` / `flag` actions, the identity stage, client-side signals, browser and signed
agents, API / MCP, a text classifier, robots.txt generation, rate limiting in general.

**Not in the Packagist API:** `tests/`, `demo/`, `specs/`, `.specify/`, `.cursor/` (excluded from the archive). The
demo is illustrative only.

## Validating the functional spec

```bash
make test-coverage-100   # PHPUnit (Unit, Integration, Database on SQLite) + 100 % of src/
make test-with-db        # Database suite on MySQL 8.4, MariaDB 11.4 and PostgreSQL 17 (REQ-TEST-005)
make phpstan igor        # PHPStan level max + FrankenPHP worker rulesets, Igor worker-state audit
composer deptrac         # layer rules (REQ-ARCH-002)
composer qa              # cs-check + test
make qa                  # the same in the container
make release-check       # the whole pre-release chain
```

Coverage floor: **100 %** of `src/`. Any behaviour change ships with tests under `tests/`.

## Requirement identifiers

| `REQ-*` | Where | Meaning |
| --- | --- | --- |
| REQ-MAKE-001 / 002 | `Makefile` (`help`, `ensure-up`, `release-check`) | Standard targets, sequential release chain |
| REQ-MAKE-007 | `Makefile` `down-dev` | Stop without removing volumes |
| REQ-MAKE-008 | `Makefile` `update-deps` | Bundle then demo dependency updates (optional monorepo include) |
| REQ-MAKE-010 | `Makefile` `COMPOSE_BIN` | Docker Compose V2 first |
| REQ-MAKE-004 / REQ-I18N-002 | `Makefile` `validate-translations` | YAML syntax and key parity of the locales |
| REQ-TEST-003 / 006 | `Makefile` `test-coverage-100`, `coverage-check` | 100 % gate |
| REQ-TEST-005 | `Makefile` `test-with-db`, `test-coverage-with-db` | Database suite on a server |
| REQ-TEST-011 | `Makefile` `demo-smoke`; CI "Demo smoke" | Demo boots, HTTP 200 |
| REQ-DEMO-013 | `Makefile` `test-e2e`; `e2e.yml` | Playwright e2e |
| REQ-CS-001 | `Makefile` `validate-phpdoc` | PHPDoc on every class and public method |
| REQ-CS-008 | `Makefile` `igor` | Igor worker-state audit |
| REQ-ARCH-002 | `deptrac.yaml`, `composer deptrac` | Layer dependencies |
| REQ-TWIG-004 / 005 | `Makefile` `check-twig-extra`, `check-no-raw-html-form` | Twig Extra in Twig demos; no raw form tags |
| REQ-REL-003 | `Makefile` `check-open-prs` | No open PRs left at release |
| REQ-GIT-001 | `Makefile` `setup-hooks`, `check-no-cursor-coauthor`, `strip-cursor-coauthor-from-history`; CI job "Git history" | No agent co-author trailers |
| REQ-RUNTIME-003 | CI job "Databases" | Real-database concurrency suite |

When scripted behaviour changes, update the matching anchor comment and this table in the same pull request.

## Contributor workflow

1. **Clarify** the behaviour against the baseline spec (add or adjust `US-*`, `FR-*`,
   `SC-*` first).
2. **Implement with tests**: a failing test first where practical; keep the 100 % gate, PHPStan, Deptrac, Igor and
   the worker test green.
3. **Anchor scripts**: tooling changes keep or add their `REQ-*` comment.
4. **Ship integrator docs**: USAGE / CONFIGURATION / DETECTION / SECURITY / CHANGELOG / UPGRADING whenever behaviour or
   configuration changes; refresh `specs/001-baseline/code-inventory.md` when `src/` files change.

## Relationship to Engram

[ENGRAM.md](ENGRAM.md) covers the organisation-wide plane (Engram MCP memory, `.cursor/mcp.json`, checklist hygiene).
This document covers the product plane (behaviour and traceability). Neither replaces the other; Engram points here
for local `REQ-*` traceability.

## GitHub Spec Kit

The repository is initialised for GitHub Spec Kit (`specify init --here --force --integration cursor-agent --script
sh`; `.specify/`, Cursor Agent skills in `.cursor/skills/speckit-*`). The full manual (install, initialise, navigate
`.specify/` vs `specs/`, skills) is [SPEC-KIT.md](SPEC-KIT.md). The baseline lives in
[`specs/001-baseline/`](../specs/001-baseline/): `spec.md` (scenarios, requirements, success criteria) and
`code-inventory.md` (every file of `src/` mapped to `FR-*`). Keep the inventory aligned with `src/` in every pull
request that adds, moves or removes a source file.

## See also

- [GitHub Spec Kit](SPEC-KIT.md) · [Baseline spec](../specs/001-baseline/spec.md)
- [Usage](USAGE.md) · [Configuration](CONFIGURATION.md) · [Installation](INSTALLATION.md)
- [Contributing](CONTRIBUTING.md) · [Release](RELEASE.md)
- [Demo with FrankenPHP](DEMO-FRANKENPHP.md) · [FrankenPHP worker audit](FRANKENPHP-WORKER-AUDIT.md)
