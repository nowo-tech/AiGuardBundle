# Feature Specification: AiGuardBundle baseline

**Feature Branch**: `001-baseline`
**Created**: 2026-12-17
**Status**: Baseline of release 0.1.0 (edge classification, policy, catalog sync, decision storage, events)
**Input**: The accepted design contract v0.1 (owner answers Q-AG-1 … 17 and Beacon answers QB-AG, 2026-12-17) and the
0.1.0 source tree.

Related: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/USAGE.md`](../../docs/USAGE.md),
[`docs/DETECTION.md`](../../docs/DETECTION.md), [`docs/SECURITY.md`](../../docs/SECURITY.md),
[`docs/PRIVACY.md`](../../docs/PRIVACY.md), [`code-inventory.md`](code-inventory.md).

## Summary

AiGuardBundle classifies the requests of host-declared zones as AI crawler traffic (verified, spoofed, declared,
attributed agent, suspected automation, unknown) using the `nowo-tech/ai-crawler-catalog` data and the vendors'
published address ranges, applies a per-zone policy (allow, log, block; observe by default), answers blocked requests
with a 403, and records decisions as privacy-preserving rows and daily aggregates. Configuration root
`nowo_ai_guard` (strict). Main surfaces: the request listener, `#[AiGuardZone]`, `#[AsAiGuardDetector]`, the ports
in `Nowo\AiGuardBundle\Domain\Port`, the events in `Domain\Event`, the console commands
`nowo:ai-guard:{catalog:sync,catalog:import,catalog:status,classify,purge}`, the Messenger message
`RecordAiGuardDecision`, and the tables `<prefix>ai_guard_decision`, `<prefix>ai_guard_daily_stat`,
`<prefix>ai_guard_catalog_state`.

## User scenarios

### US-01 — See AI crawler traffic (Priority: P1)

A site owner declares zones in observe mode. **Acceptance:** every classified request adds one hit to the daily
aggregate of its zone, tenant, class, operator, purpose, action and would-be action; notable decisions are stored with
reason and rule; nothing is blocked.

### US-02 — Enforce a policy (Priority: P1)

**Acceptance:** in an enforcing zone a spoofed crawler and a rule-matched crawler get 403 (`AIG_001`), HTML or
problem+json; search engines pass through the default allowlist; a dry-run rule only logs.

### US-03 — Verify claims (Priority: P1)

**Acceptance:** a catalog token from inside the operator's fresh ranges is `verified_bot`; from outside,
`spoofed_bot`; without ranges, with stale ranges or without an address, `declared_bot`.

### US-04 — Keep ranges current (Priority: P1)

**Acceptance:** the sync downloads each feed through OutboundUrlGuard, refuses implausible feeds while keeping the
previous ones, records history and events; workers use new ranges within `refresh_seconds` without restart; air-gapped
hosts import files.

### US-05 — No cost, no breakage on requests (Priority: P1)

**Acceptance:** no database query, network call or lock while handling a request; decisions are written on
`kernel.terminate`; any guard failure allows the request (unless fail-closed).

### US-06 — Tenants (Priority: P2)

**Acceptance:** a host resolver and policy provider give a tenant its own rules and a lower mode within
`tenant_overridable`; spoofed crawlers ignore tenant overrides; the default adapters apply the instance policy.

### US-07 — Worker mode and contention (Priority: P2)

**Acceptance:** one kept-alive kernel serves thousands of requests of several tenants with flat memory and no state
carried between requests; concurrent writers never lose an aggregate count; a Messenger redelivery never duplicates a
row.

## Functional requirements

### Bundle and DI

- **FR-BUNDLE-001**: The bundle registers without configuration (classifying nothing until a zone is declared);
  services are defined explicitly; the Doctrine mapping (XML or attributes) and the Twig namespace are prepended.
- **FR-BUNDLE-002**: The `nowo_ai_guard` tree is strict: unknown keys, enum values, zone ids, patterns, table prefix
  and later actions (`challenge`, `throttle`, `flag`) fail the build; `#[AiGuardZone]` must name a declared zone;
  OutboundUrlGuardBundle is required while outbound downloads are enabled.

### Model

- **FR-MODEL-001**: Value objects and enums for verdicts, decisions, modes, actions, purposes, bands, confidence,
  signals, zones, tenants and request facts validate their invariants and carry no framework type.
- **FR-MODEL-002**: Runtime settings (`AiGuardSettings`, declared keys, clamped) come from a port, default the
  configuration (REQ-RUNTIME-004).

### Catalog

- **FR-CATALOG-001**: The catalog package data is loaded once, validated and compiled with the accepted ranges into an
  immutable snapshot (token regex, merged sorted intervals, version).
- **FR-CATALOG-002**: Range feeds are fetched over HTTPS through OutboundUrlGuard (host allowlist, DNS pinning, no
  redirects, timeout, size cap), parsed strictly and accepted only through the plausibility gate (network count and
  covered address space bounded, first downloaded feed capped); history is kept; events report updates and failures;
  import works offline.
- **FR-CATALOG-003**: Accepted ranges are stored atomically in a per-node file; workers re-check its stamp every
  `refresh_seconds` and keep the previous snapshot on errors.

### Classification

- **FR-CLASSIFY-001**: Verdict steps: token + in range → verified; fresh ranges + outside → spoofed; no / stale ranges
  or no address → declared; tokens of two operators → `UA_CONFLICT` evidence; agent ranges → attributed agent.
- **FR-CLASSIFY-002**: Evidence scoring from detectors (tagged, prioritised) with per-group maximum, clamped weights,
  configurable overrides and the zone's prior and bands.

### Policy

- **FR-POLICY-001**: Zones by controller attribute, path, route glob or host; exempt paths; a default zone (off unless
  declared); the effective mode is the lowest of global, zone and tenant modes.
- **FR-POLICY-002**: Allowlist (never for spoofs), tenant rules (bounded, never for spoofs), zone rules (first match),
  default action; evidence-only downgrade; observe and dry run log the would-be action. The `authenticated` condition
  and `allow_evidence_block: true` are refused at build until the identity stage (0.4); allowlist CIDRs broader than
  /8 (IPv4) or /16 (IPv6) are refused. Patterns match the percent-decoded path; IPv4-mapped clients are unmapped.

### Edge

- **FR-EDGE-001**: The `kernel.request` listener guards main requests (not exempt, profiler or sub-requests), keeps
  verdict, decision and pending record on the request, and fails open (or closed when the zone says so).
- **FR-EDGE-002**: Blocked responses: 403, `no-store`, Twig page (overridable, translated) or problem+json with
  `AIG_001` / `AIG_002` and the decision reference.
- **FR-EDGE-003**: Request facts use the trusted-proxy client address and an allowlist of headers; one warning per
  process when forwarding headers arrive without trusted proxies.

### Decisions and storage

- **FR-DECISION-001**: Decision records carry the verdict summary, a monthly-keyed prefix hash, a monthly-keyed
  User-Agent hash, a bot-only excerpt, route, correlation id and catalog version; notable decisions and a sample of allows are stored as
  rows.
- **FR-DECISION-002**: Records are written on `kernel.terminate` through a sink: the DBAL store or a Messenger message;
  `store: none` keeps nothing.
- **FR-STORAGE-001**: DBAL stores: idempotent row insert and atomic aggregate upsert in one write unit; sync history
  with trim; chunked purges; read-only Doctrine entities with prefix and exact collations.
- **FR-CONCURRENCY-001**: Write units of transaction-doctrine replay transient failures and give up with CONFLICT_001
  (console exit 75).

### Events and console

- **FR-EVENT-001**: `AiTrafficClassified` (non-unknown, sampled unknown), `AiPolicyEnforced` (interrupting actions),
  `AiCatalogUpdated`, `AiCatalogSyncFailed`; ids and codes only.
- **FR-CONSOLE-001**: `catalog:sync`, `catalog:import`, `catalog:status`, `classify` (simulation, no events, no
  record), `purge`, with exit codes 0 / 1 / 2 / 75.

### Translations

- **FR-I18N-001**: The blocked page in en, es, it, fr, pt, de, nl, ca, eu, gl with key parity.

## Key entities

| Entity | Table | Notes |
| --- | --- | --- |
| Decision | `<prefix>ai_guard_decision` | id (UUID v7), notable decisions, 30-day retention |
| Daily stat | `<prefix>ai_guard_daily_stat` | composite key, `hits` counter, 400-day retention |
| Catalog state | `<prefix>ai_guard_catalog_state` | sync history per source |

## Success criteria

- **SC-001**: Every file under `src/` appears in [`code-inventory.md`](code-inventory.md) (120 / 120 at 0.1.0).
- **SC-002**: The verdict table of [`docs/DETECTION.md`](../../docs/DETECTION.md) holds for each step (unit tests).
- **SC-003**: A spoofed crawler is never allowlisted nor covered by a tenant rule (unit tests).
- **SC-004**: Four concurrent writers on one aggregate key lose no count on SQLite, MySQL 8.4, MariaDB 11.4 and
  PostgreSQL 17; a redelivered stored decision is not duplicated.
- **SC-005**: One kernel serves 5 000 requests of two tenants and none, with a ranges swap, every answer correct and
  memory growth under 2 MiB.
- **SC-006**: PHPUnit passes with 100 % coverage of `src/`; PHPStan level max with the `phpstan-frankenphp` rulesets,
  Deptrac, Igor, PHP-CS-Fixer and Rector are green.

## Non-goals

- Admin UI, challenge / throttle / flag actions, appeals, browser and signed agents, API / MCP, text scoring (0.2+).
- Reverse-DNS verification, robots.txt generation, general rate limiting.

## Assumptions

- The host configures trusted proxies; the ranges file is synced on every node; host ports answer from memory.

## Validation commands

```bash
make test-coverage-100   # PHPUnit + 100 % of src/
make test-with-db        # database suite on MySQL, MariaDB and PostgreSQL
make phpstan igor        # static analysis and worker-state audit
composer deptrac         # layer rules
composer qa              # cs-check + test
make release-check       # the whole pre-release chain
```
