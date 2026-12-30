# Feature Specification: AiGuardBundle baseline

**Feature Branch**: `001-baseline`
**Created**: 2026-12-17
**Status**: Baseline of release 0.3.0 (edge classification, policy, catalog sync, decision storage, events, admin
pages, allow entries, challenge, appeals, reverse DNS, shared ranges)
**Last updated**: 2026-12-30
**Input**: The accepted design contract v0.1 (2026-12-17) and the 0.3.0 source tree.

Related: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/USAGE.md`](../../docs/USAGE.md),
[`docs/DETECTION.md`](../../docs/DETECTION.md), [`docs/SECURITY.md`](../../docs/SECURITY.md),
[`docs/PRIVACY.md`](../../docs/PRIVACY.md), [`code-inventory.md`](code-inventory.md).

## Table of contents

- [Summary](#summary)
- [User scenarios](#user-scenarios)
  - [US-01 — See AI crawler traffic (Priority: P1)](#us-01--see-ai-crawler-traffic-priority-p1)
  - [US-02 — Enforce a policy (Priority: P1)](#us-02--enforce-a-policy-priority-p1)
  - [US-03 — Verify claims (Priority: P1)](#us-03--verify-claims-priority-p1)
  - [US-04 — Keep ranges current (Priority: P1)](#us-04--keep-ranges-current-priority-p1)
  - [US-05 — No cost, no breakage on requests (Priority: P1)](#us-05--no-cost-no-breakage-on-requests-priority-p1)
  - [US-06 — Tenants (Priority: P2)](#us-06--tenants-priority-p2)
  - [US-07 — Worker mode and contention (Priority: P2)](#us-07--worker-mode-and-contention-priority-p2)
  - [US-08 — Review decisions in admin pages (Priority: P2)](#us-08--review-decisions-in-admin-pages-priority-p2)
  - [US-09 — Exempt a visitor (Priority: P2)](#us-09--exempt-a-visitor-priority-p2)
  - [US-10 — Challenge instead of block (Priority: P2)](#us-10--challenge-instead-of-block-priority-p2)
  - [US-11 — Appeal a decision (Priority: P2)](#us-11--appeal-a-decision-priority-p2)
  - [US-12 — Verify operators without ranges (Priority: P2)](#us-12--verify-operators-without-ranges-priority-p2)
- [Functional requirements](#functional-requirements)
  - [Bundle and DI](#bundle-and-di)
  - [Model](#model)
  - [Catalog](#catalog)
  - [Classification](#classification)
  - [Policy](#policy)
  - [Edge](#edge)
  - [Allow entries](#allow-entries)
  - [Admin pages](#admin-pages)
  - [Challenge](#challenge)
  - [Appeals and personal data](#appeals-and-personal-data)
  - [Decisions and storage](#decisions-and-storage)
  - [Events and console](#events-and-console)
  - [Translations](#translations)
- [Key entities](#key-entities)
- [Success criteria](#success-criteria)
- [Non-goals](#non-goals)
- [Assumptions](#assumptions)
- [Validation commands](#validation-commands)

## Summary

AiGuardBundle classifies the requests of host-declared zones as AI crawler traffic (verified, spoofed, declared,
attributed agent, suspected automation, unknown) using the `nowo-tech/ai-crawler-catalog` data, the vendors'
published address ranges and, opt-in, reverse DNS. It applies a per-zone policy (allow, log, challenge, block;
observe by default), answers blocked requests with a 403 and, in opted-in zones, shows a proof-of-work interstitial,
and records decisions as privacy-preserving rows and daily aggregates. Optional parts, off by default: admin pages,
database allow entries, appeals, reverse DNS verification and a simulator. Configuration root `nowo_ai_guard`
(strict). Main surfaces: the request listener, `#[AiGuardZone]`, `#[AsAiGuardDetector]`, the ports in
`Nowo\AiGuardBundle\Domain\Port`, the events in `Domain\Event`, the `nowo_ai_guard` route loader, the console
commands `nowo:ai-guard:{catalog:sync,catalog:import,catalog:status,classify,purge,rdns:verify,allowlist:add,
allowlist:list,allowlist:revoke,allowlist:compile,decisions:backfill-reference,personal-data}`, the Messenger message
`RecordAiGuardDecision`, and the tables listed in [Key entities](#key-entities).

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

### US-08 — Review decisions in admin pages (Priority: P2)

**Acceptance:** with `ui.enabled` a user with an access role sees the overview, decisions, one decision and the catalog
status; changes need a manage role and a CSRF token and are refused when the value changed since it was shown.

### US-09 — Exempt a visitor (Priority: P2)

**Acceptance:** with `allowlist.database` an admin creates an expiring allow entry (network prefix, verified operator
or CIDR); each node applies it from its snapshot file; a spoofed claim is never allowed.

### US-10 — Challenge instead of block (Priority: P2)

**Acceptance:** in an opted-in, enforcing zone a browser navigation gets a proof-of-work page, and a solved challenge
gives a signed pass cookie that turns `challenge` into `allow`, never a block.

### US-11 — Appeal a decision (Priority: P2)

**Acceptance:** with `appeals.enabled` the blocked and challenge pages link to a form; an admin approves or rejects
with a reply that the visitor reads on the status page.

### US-12 — Verify operators without ranges (Priority: P2)

**Acceptance:** with `rdns.enabled` a claim is verified by forward-confirmed reverse DNS outside the request path; a
failed check never makes a request `spoofed_bot`.

## Functional requirements

### Bundle and DI

- **FR-BUNDLE-001**: The bundle registers without configuration (classifying nothing until a zone is declared);
  services are defined explicitly; the Doctrine mapping (XML or attributes), the Twig namespace and the form profile
  of the bundle's forms are prepended. Optional parts register only when enabled.
- **FR-BUNDLE-002**: The `nowo_ai_guard` tree is strict: unknown keys, enum values, zone ids, patterns, table prefix,
  later actions (`throttle`, `flag`) and `challenge` in a zone that did not opt in fail the build; `#[AiGuardZone]`
  must name a declared zone; OutboundUrlGuardBundle is required while outbound downloads are enabled; the admin
  pages, challenge, appeals, database runtime settings and a shared ranges secret check their requirements at build.

### Model

- **FR-MODEL-001**: Value objects and enums for verdicts, decisions, modes, actions, purposes, bands, confidence,
  signals, zones, tenants and request facts validate their invariants and carry no framework type.
- **FR-MODEL-002**: Runtime settings (`AiGuardSettings`, declared keys, clamped) come from a port, default the
  configuration (REQ-RUNTIME-004). With `runtime.<name>.source` `db` or `db_then_env` they are read and written
  through `nowo-tech/runtime-setting-contract`, with bounds checked on every value; without a writer they are
  read-only.

### Catalog

- **FR-CATALOG-001**: The catalog package data is loaded once, validated and compiled with the accepted ranges into an
  immutable snapshot (token regex, merged sorted intervals, version).
- **FR-CATALOG-002**: Range feeds are fetched over HTTPS through OutboundUrlGuard (host allowlist, DNS pinning, no
  redirects, timeout, size cap), parsed strictly and accepted only through the plausibility gate (network count and
  covered address space bounded, first downloaded feed capped); history is kept; events report updates and failures;
  import works offline.
- **FR-CATALOG-003**: Accepted ranges are stored atomically in a per-node file; workers re-check its stamp every
  `refresh_seconds` and keep the previous snapshot on errors.
- **FR-CATALOG-004**: With `catalog.store: cache` the ranges live in a shared PSR-6 pool as signed (HMAC), size-bounded
  generations with a marker; a lost or refused copy is never published over, and `catalog:sync --allow-partial` is the
  operator's way to fill an empty store.
- **FR-RDNS-001**: With `rdns.enabled` an address whose claim waits for reverse DNS is stored as a candidate after the
  response, capped per entry and network; verify runs hold a lock and stay within lookup and time budgets.
- **FR-RDNS-002**: Verification is PTR suffix match at a label boundary plus forward confirmation, through the built-in
  DNS client (UDP, TCP on truncation) or a host resolver; verified addresses join the ranges, failures are remembered
  as keyed hashes.

### Classification

- **FR-CLASSIFY-001**: Verdict steps: token + in range → verified; fresh ranges + outside → spoofed; no / stale ranges
  or no address → declared; tokens of two operators → `UA_CONFLICT` evidence; agent ranges → attributed agent.
- **FR-CLASSIFY-002**: Evidence scoring from detectors (tagged, prioritised) with per-group maximum, clamped weights,
  configurable overrides and the zone's prior and bands.

### Policy

- **FR-POLICY-001**: Zones by controller attribute, path, route glob or host; exempt paths; a default zone (off unless
  declared); the effective mode is the lowest of global, zone and tenant modes.
- **FR-POLICY-002**: Allowlist (never for spoofs), tenant rules (bounded, never for spoofs), zone rules (first match),
  database allow entries, default action; evidence-only downgrade; observe and dry run log the would-be action. The `authenticated` condition
  and `allow_evidence_block: true` are refused at build until the identity stage (0.4); allowlist CIDRs broader than
  /8 (IPv4) or /16 (IPv6) are refused. Patterns match the percent-decoded path; IPv4-mapped clients are unmapped.

### Edge

- **FR-EDGE-001**: The `kernel.request` listener guards main requests (not exempt, profiler or sub-requests), keeps
  verdict, decision and pending record on the request, and fails open (or closed when the zone says so).
- **FR-EDGE-002**: Blocked responses: 403, `no-store`, Twig page (overridable, translated) or problem+json with
  `AIG_001` / `AIG_002` and the decision reference.
- **FR-EDGE-003**: Request facts use the trusted-proxy client address and an allowlist of headers; one warning per
  process when forwarding headers arrive without trusted proxies.

### Allow entries

- **FR-ALLOW-001**: Database allow entries (prefix as keyed hash, verified operator, CIDR no wider than /8 or /16)
  with zone, tenant, reason, expiry and version; one active entry per kind, value, zone and tenant; created and revoked
  with one validator from the pages, the console or an approved appeal.
- **FR-ALLOW-002**: Each node compiles the entries in force into a snapshot file (atomic, lock, mode 0640); the request
  path reads only that file and keeps the last good copy.

### Admin pages

- **FR-ADMIN-001**: Access goes through `AiGuardAccessCheckerInterface` (default: `security.access_roles` to view,
  `security.manage_roles` to change), an access check event and an actor resolver; nobody signed in is denied unless
  `allow_unauthenticated`.
- **FR-ADMIN-002**: With `ui.enabled` the `nowo_ai_guard` route loader registers read pages: overview (7 and 30 days),
  decision list (keyset pager, filters, reference search), one decision and catalog status.
- **FR-ADMIN-003**: Policy pages: zones, zone mode switch with a 7-day preview, runtime settings and allow entries;
  changes post CSRF forms and are refused when the value changed meanwhile.
- **FR-ADMIN-004**: With `ui.simulator` a page shows how a described request would be classified and decided, without
  storing, counting or dispatching anything.
- **FR-AUDIT-001**: Every runtime policy change is recorded with its actor, codes only, through the log sink, the audit
  bundle or a host sink; a failing sink never undoes the change.

### Challenge

- **FR-CHALLENGE-001**: A zone opts in with `challenge.enabled`; only an enforcing zone acts. Verified bots are never
  challenged, a spoofed claim asked for a challenge is blocked, and requests that cannot show the page get the
  fallback.
- **FR-CHALLENGE-002**: The interstitial is `no-store`, translated and overridable, posts the proof of work, the zone
  and a same-origin return path, and carries `AIG_003` and the decision reference.
- **FR-CHALLENGE-003**: The verify endpoint limits attempts per site and per client network, checks a single-use proof
  of work through `ChallengeProviderInterface` (default: the proof-of-work form bundle) and redirects with a 303.
- **FR-CHALLENGE-004**: The stateless pass cookie is HMAC-signed with rotating keys and bound to the client network,
  User-Agent and zones, for `challenge.pass_ttl`.

### Appeals and personal data

- **FR-APPEAL-001**: The blocked and challenge pages link to a public form with a signed, time-bounded token; form
  token, proof of work, rate limits, message limits and `max_open` guard it; answers do not reveal whether a reference
  exists.
- **FR-APPEAL-002**: One open appeal per reference; appeals are stored without client address, expire after
  `retention.appeals_days`.
- **FR-APPEAL-003**: Instance admins review the queue and approve or reject with a required reply; an approval can
  create an allow entry, never for a spoofed claim.
- **FR-PRIVACY-001**: Count, export and erase personal data by contact e-mail or tenant, through a port and a command.

### Decisions and storage

- **FR-DECISION-001**: Decision records carry the verdict summary, a monthly-keyed prefix hash, a monthly-keyed
  User-Agent hash, a bot-only excerpt, route, correlation id and catalog version; notable decisions and a sample of allows are stored as
  rows, each with a 10-character reference.
- **FR-DECISION-002**: Records are written on `kernel.terminate` through a sink: the DBAL store or a Messenger message;
  `store: none` keeps nothing.
- **FR-STORAGE-001**: DBAL stores: idempotent row insert and atomic aggregate upsert in one write unit; sync history
  with trim; chunked purges; read-only Doctrine entities with prefix and exact collations; keyset admin reads; an
  idempotent backfill of the reference column.
- **FR-CONCURRENCY-001**: Write units of transaction-doctrine replay transient failures and give up with CONFLICT_001
  (console exit 75).

### Events and console

- **FR-EVENT-001**: `AiTrafficClassified` (non-unknown, sampled unknown), `AiPolicyEnforced` (interrupting actions),
  `AiCatalogUpdated`, `AiCatalogSyncFailed`, `AiRdnsVerified`, `AiPolicyChanged`, `AiChallengeIssued`,
  `AiChallengePassed`, `AiAppealSubmitted`, `AiAppealResolved`; ids and codes only.
- **FR-CONSOLE-001**: `catalog:sync`, `catalog:import`, `catalog:status`, `classify` (simulation, no events, no
  record), `purge`, `rdns:verify`, with exit codes 0 / 1 / 2 / 75.
- **FR-CONSOLE-002**: `allowlist:add`, `allowlist:list`, `allowlist:revoke`, `allowlist:compile`,
  `decisions:backfill-reference` and `personal-data`.

### Translations

- **FR-I18N-001**: Blocked, challenge, appeal and admin pages in en, es, it, fr, pt, de, nl, ca, eu, gl with key parity.

## Key entities

| Entity | Table | Notes |
| --- | --- | --- |
| Decision | `<prefix>ai_guard_decision` | UUID v7 id, reference, notable decisions, 30-day retention |
| Daily stat | `<prefix>ai_guard_daily_stat` | composite key, `hits` counter, 400-day retention |
| Catalog state | `<prefix>ai_guard_catalog_state` | sync history per source |
| Allow entry | `<prefix>ai_guard_allow_entry` | `active_key` unique while in force |
| Appeal | `<prefix>ai_guard_appeal` | `open_key` unique while open |
| Reverse DNS candidate | `<prefix>ai_guard_rdns_candidate` | raw address, at most 24 hours |
| Reverse DNS negative | `<prefix>ai_guard_rdns_negative` | keyed address hash with expiry |

## Success criteria

- **SC-001**: Every file under `src/` appears in [`code-inventory.md`](code-inventory.md) (293 / 293 at 0.3.0).
- **SC-002**: The verdict table of [`docs/DETECTION.md`](../../docs/DETECTION.md) holds for each step (unit tests).
- **SC-003**: A spoofed crawler is never allowlisted nor covered by a tenant rule (unit tests).
- **SC-004**: Four concurrent writers on one aggregate key lose no count on SQLite, MySQL 8.4, MariaDB 11.4 and
  PostgreSQL 17; a redelivered stored decision is not duplicated.
- **SC-005**: One kernel serves 5 000 requests of two tenants and none, with a ranges swap, every answer correct and
  memory growth under 2 MiB.
- **SC-006**: PHPUnit passes with 100 % coverage of `src/`; PHPStan level max with the `phpstan-frankenphp` rulesets,
  Deptrac, Igor, PHP-CS-Fixer and Rector are green.

## Non-goals

- `throttle` and `flag` actions, the identity stage (`authenticated` condition), client-side signals, browser and
  signed agents, API / MCP, a text classifier.
- robots.txt generation, general rate limiting.

## Assumptions

- The host configures trusted proxies; ranges and the allow snapshot reach every node (sync, compile or the shared
  store); host ports answer from memory; the host protects the admin prefix with its firewall as well.

## Validation commands

```bash
make test-coverage-100   # PHPUnit + 100 % of src/
make test-with-db        # database suite on MySQL, MariaDB and PostgreSQL
make phpstan igor        # static analysis and worker-state audit
composer deptrac         # layer rules
composer qa              # cs-check + test
make release-check       # the whole pre-release chain
```
