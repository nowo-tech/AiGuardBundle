# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Read-only admin pages (`ui.enabled: false` by default; import the routes with `type: nowo_ai_guard`, prefix
  `ui.path_prefix`, default `/admin/ai-guard`): an overview of the last 7 and 30 days from the daily aggregates (hits,
  blocks, what observe zones would block or challenge, spoofed claims, catalog health, breakdown per zone, class and
  action, top operators), the decision list (keyset pager, filters by zone, class, operator, action, would-action,
  tenant and date) with the search by the reference shown on the 403 page (case-insensitive, `I` / `L` read as `1`,
  `O` as `0`), the decision page (codes, rule, evidence, catalog version, the first 8 hex characters of the prefix
  hash, the User-Agent excerpt only for bot classes) and the catalog status per source. UiKit scaffolds, a FormKit
  filter form, 10 locales.
- House access pattern for the pages (REQ-UI-002): `security.access_roles` / `manage_roles` (default `ROLE_ADMIN`),
  `security.access_checker` (an `AiGuardAccessCheckerInterface` service, or `allow_all` for demos, which needs
  `allow_unauthenticated: true`), the `nowo_ai_guard.access_check` event (`AiGuardAccessCheckEvent`: grant or deny,
  per page and per decision, with the tenant of the decision or of the filter), `ActorResolverInterface` (default:
  the signed-in user's identifier and reachable roles). The default checker treats role holders as instance admins.
- `reference` column on `ai_guard_decision` (CHAR(10), indexed), written for every new row, and
  `nowo:ai-guard:decisions:backfill-reference [--chunk=1000]` for rows stored before (idempotent).
- Ports `DecisionReaderInterface` (admin reads, never on the request path) and `DecisionReferenceBackfillInterface`.
- `ui.enabled` fails the build without UiKit, FormKit, TwigBundle, SecurityBundle (unless
  `security.allow_unauthenticated`), forms, the translator or CSRF protection.
- Database allow entries (`allowlist.database: false` by default; needs `decisions.store: dbal`): prefix (an
  address, stored only as an HMAC of its /24 or /48 under `allowlist.prefix_key_secret`, at least 32 bytes, default
  `kernel.secret`), operator (a catalog operator, verified claims only) and network (CIDR no wider than /8 or /16)
  entries, each with a zone, a tenant, a reason, an expiry of 1 to `allowlist.max_days` (default 90) days, versioned
  revoke and one active entry per kind, value, zone and tenant (`active_key` unique index). Spoofed claims are never
  allowed. New table `ai_guard_allow_entry`.
- Per-node allowlist snapshot (`allowlist.snapshot_path`): compiled atomically (temporary file and rename, a lock
  file serialises concurrent compiles, an unchanged list is not rewritten) after every change on the node and by
  `nowo:ai-guard:allowlist:compile`, to schedule every minute on every node. The request path reads only the file,
  checks its stamp every `catalog.refresh_seconds` and keeps the last good snapshot when the file is broken (worker
  mode safe, no database query).
- Allowlist, zones and runtime settings pages: create and revoke entries, switch a zone's mode with a 7-day "would"
  preview from the daily aggregates, change runtime settings. Change forms post CSRF tokens, open in deferred
  dialogs (the same URL serves the full page without JavaScript), refuse a value changed meanwhile, need
  `security.manage_roles` and are checked again with the tenant of the entry. Without a runtime settings writer the
  settings and zone modes are read-only and the pages show how to change them.
- Runtime settings through `nowo-tech/runtime-setting-contract` (new requirement): a `runtime` node with one entry
  per setting (`mode`, `zone_modes`, `sample_rate`, `event_sample_rate`, `decisions_days`, `aggregates_days`,
  `allow_entries_days`; `source` env by default, `on_error` fallback). With a database source the bundle reads the
  values through the contract's resolver and writes them through its updater; `config_provider` still wins.
- Audit trail of every policy change with its actor (`AiPolicyChanged` event; codes only, never an address): the
  log sink (`audit.log_level`, `ai_guard` channel) by default, the audit bundle's action log when its recorder is
  registered (`audit.auditkit`), or a host `AiGuardAuditSinkInterface` (`audit.sink`). A failing sink, snapshot
  compile or listener keeps the change.
- `retention.allow_entries_days` (default 90): `nowo:ai-guard:purge` also deletes expired and revoked entries past it;
  a failing settings provider purges with the configured retention.
- Commands `nowo:ai-guard:allowlist:compile`, `allowlist:list`, `allowlist:add` and `allowlist:revoke` (actor
  `cli:<user>`).
- `challenge` action (proof-of-work interstitial), opt-in per zone with `zones.<id>.challenge.enabled` (false by
  default, nothing changes on upgrade). Valid in rules, `default_action` and `tenant_overridable` of a zone that
  opted in; anywhere else it fails the build. In such a zone an evidence-only verdict that a rule would block becomes
  a challenge (`evidence_action`, default `challenge` there, `log` elsewhere). Only in `enforce`: `observe` records
  `would_action: challenge`.
- Interstitial for `GET` / `HEAD` requests that answer HTML (status `zones.<id>.challenge.status`, 403 by default;
  `Cache-Control: no-store, private`, `Vary: Cookie`, `X-Robots-Tag: noindex`; overridable Twig template
  `challenge.html.twig`, 10 locales, code `AIG_003` and the decision reference). Other requests get
  `challenge.fallback` (`log` by default, or `block`).
- Verify endpoint `POST challenge.path` (default `/_ai-guard/challenge`, route `nowo_ai_guard_challenge` of the
  `nowo_ai_guard` route loader, exempt from classification): rate limit per client network (`challenge.rate_limit`,
  30 per minute in a cache pool, keyed hash of the /24 or /48), single-use proof-of-work verification, then a pass
  cookie and a 303 to the return path, which must be a same-origin path (anything else goes to `/`).
- Stateless pass cookie `__Host-aig_pass` (Secure, HttpOnly, SameSite=Lax, Path=/): HMAC-SHA256 under the env-only
  `challenge.secret` (required, at least 32 bytes) over the zones (up to 16 per cookie), the expiry, the key id and
  the hashes of the client's /24 or /48 and of the User-Agent, checked in constant time. Lifetime
  `challenge.pass_ttl` (1800 s, runtime setting `challenge.pass_ttl`, 60 to 86400). Key rotation with `key_id` and
  `previous` (previous keys are accepted, never issued). No database on the request path.
- A pass turns only `challenge` into `allow` (reason `challenge_passed`); it never changes a block. Verified bots and
  agents are never challenged (a challenge becomes `log`, reason `verified_no_challenge`; a challenge rule that only
  matches verified classes fails the build); a spoofed claim asked for a challenge is blocked (`challenge_refused`).
- Default provider: the proof-of-work form bundle (AltchaTypeBundle `^1.5.2`, profile `challenge.altcha_profile`,
  default `ai_guard`, declared by the bundle when the host has none). A zone that enables challenge without it (and
  without a host `challenge.provider`), without its replay protection, without `symfony/asset` or without
  `symfony/rate-limiter` fails the build. Ports `ChallengeProviderInterface` and `PassTokenCodecInterface`.
- Events `AiChallengeIssued` (every interstitial, ids and codes) and `AiChallengePassed` (zone and expiry).

## [0.1.0] - 2026-12-17

### Added

- First release slice (0.1.0, not tagged yet).
- Request classification for the zones the host declares (paths, route globs, hosts, `#[AiGuardZone]`): verdicts
  `verified_bot`, `spoofed_bot`, `declared_bot`, `attributed_agent`, `suspected_automation`, `unknown`, from the
  `nowo-tech/ai-crawler-catalog` data, the accepted vendor ranges and evidence scoring.
- Policy per zone: ordered rules, allowlist (search engines by default; never for spoofs), modes off / observe /
  enforce (observe by default), dry-run rules, evidence downgrade, actions allow / log / block. The `authenticated`
  rule condition and `allow_evidence_block: true` are refused until the identity stage (0.4): the edge runs before
  the firewall.
- 403 responses: overridable Twig page in 10 locales, `application/problem+json` with `AIG_001` / `AIG_002`.
- Range sync through OutboundUrlGuard (`nowo:ai-guard:catalog:sync`), manual import for air-gapped hosts, parser and
  plausibility gate, ranges file per node picked up by workers without restart, `catalog:status`.
- Decision rows and daily aggregates through DBAL write units (idempotent rows, atomic counters), Messenger
  transport, `nowo:ai-guard:purge`, privacy-preserving prefix hashes with a monthly key.
- Events `AiTrafficClassified`, `AiPolicyEnforced`, `AiCatalogUpdated`, `AiCatalogSyncFailed`; evidence detectors
  (`#[AsAiGuardDetector]`); ports for runtime settings, tenants and per-tenant policy.
- Requires `nowo-tech/ai-crawler-catalog` `^0.1` from Packagist (catalog 0.1.0).
- `nowo:ai-guard:classify` to simulate a request.
- Hardening from the pre-release audit: zone and exempt patterns match the percent-decoded path; IPv4-mapped IPv6
  clients are unmapped; an extra User-Agent token without ranges cannot hide a spoof; a failing settings provider
  falls back to the configured values, and a throwing event listener or record build never changes the decision;
  the plausibility gate also bounds the covered address space and caps a first downloaded feed, and
  `catalog:import --accept-change` accepts a checked vendor expansion beyond `max_change_ratio`; the User-Agent hash
  uses the monthly key; allowlist CIDRs broader than /8 or /16 are refused.
- Demos for Symfony 8.1 and 7.4 on FrankenPHP worker mode with Playwright tests.
