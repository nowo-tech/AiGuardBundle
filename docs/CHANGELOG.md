# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Table of contents

- [[Unreleased]](#unreleased)
- [[0.3.1] - 2026-12-30](#031---2026-12-30)
- [[0.3.0] - 2026-12-24](#030---2026-12-24)
- [[0.2.1] - 2026-12-21](#021---2026-12-21)
- [[0.2.0] - 2026-12-20](#020---2026-12-20)
- [[0.1.0] - 2026-12-17](#010---2026-12-17)

## [Unreleased]

## [0.3.1] - 2026-12-30

### Fixed

- With `runtime.<setting>.source: db` and nothing stored, the configured value applies, for every setting.
- A retention with an invalid value (stored, from an environment variable, or returned by your `config_provider`)
  deletes nothing. The same applies when it cannot be read, or when the whole settings provider fails. `nowo:ai-guard:purge` logs an error with the keys,
  runs the other retentions and exits with code 1 (`RETENTION_UNUSABLE`).
- **The appeal and the challenge form render every field** (REQ-TWIG-003): `appeal.html.twig` and `challenge.html.twig`
  loop over the children of the form instead of naming each one, so a field added by a form type extension of the
  host application appears (the bundle neither validates nor stores it). The widget of the challenge provider stays
  after the fields and before the button.
- The code sample of the read-only notice carries the attributes of its UiKit theme slot (`code`), as every other slot.
- Documentation: [CONFIGURATION.md](CONFIGURATION.md#runtime-settings-req-runtime-004) said that a request is allowed when
  the settings provider throws. The code applies the configured values, modes included, and always did.

### Changed

- `RecordAiGuardDecisionHandler` is registered by its `#[AsMessageHandler]` attribute instead of a tag in the
  bundle's definitions. It exists only with `decisions.transport: messenger`, as before.

### Documentation

- New [TEMPLATES.md](TEMPLATES.md): every template with its scaffold, variables and blocks, how to override one, and the
  contract test of the admin pages.
- [USAGE.md](USAGE.md#decisions-through-messenger): retry strategy and failure transport of the decision messages.
- [CONFIGURATION.md](CONFIGURATION.md): secret and env-only columns of the settings table, with the env-only keys; `mode` and
  `zone_modes` as a named exception; how to change the translations.
- [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md): PHP version of the demos and the `FRANKENPHP_MODE` switch.
- [PSR.md](PSR.md) describes the code of this version.

## [0.3.0] - 2026-12-24

### Added

- **Ranges shared across pods** (Beacon spec 298, Kubernetes; owner decision D-20261224-08): `catalog.store: cache`
  keeps the accepted vendor ranges in a shared PSR-6 cache pool (`catalog.cache_pool`, e.g. a Redis pool;
  `catalog.cache_key`, default `nowo_ai_guard.ranges`) instead of one `ranges.json` per node. The refresh writes one item
  with a generation (`<unix microseconds>-<content hash>`) and the whole document, then a small generation marker; each
  pod keeps its own compiled snapshot, reads the marker at most every `catalog.refresh_seconds` and recompiles when
  it changed. An unreachable (or emptied) pool keeps each pod's last good copy and logs a warning with the error code
  and exception class only; a pod that never read a generation serves the catalog without ranges, as with a missing
  file. `catalog.store: file` (the default) is unchanged. New `Infrastructure\Catalog\CacheRangesStore`, and
  `RangesJsonCodec` (the JSON document, now shared by both stores). New runtime requirement `psr/cache` (already
  installed through `symfony/framework-bundle`).
- Shared value trust: every value is signed (HMAC-SHA256 over generation and document, `catalog.cache_secret`, default
  `kernel.secret`, at least 16 bytes; `catalog.cache_previous_secrets` for a rotation) and bounded
  (`catalog.cache_max_bytes`, default 2 MiB, checked before decoding). A stored value (shared or file) holding a
  network broader than /8 (IPv4) or /16 (IPv6) is refused, and sources outside the catalog are dropped.
- No partial publish over a lost shared copy: data missing while its marker remains is `SNAPSHOT_UNAVAILABLE` for
  every writer; over an empty shared store `catalog:sync --source`, `catalog:import`, the reverse-DNS run and a full
  sync with a failed feed refuse with the new code `SNAPSHOT_EMPTY`, and only a complete full sync publishes.
  A complete full sync (every feed answered) also republishes when the data was evicted while its marker remains.
  `catalog:status` prints the shared state (`ok`, `partial`, `empty`, `marker_missing`, `lost`, `refused`,
  `secret_invalid`) and exits 1 unless it is `ok`. New port `SharedRangesStoreInterface`.
- `catalog:sync --allow-partial` (opt-in, one-shot operator action, full sync only): over a genuinely empty shared
  store (no data, no marker; never a lost or refused copy), publishes the vendors whose feed answered when another is
  down, with a `SNAPSHOT_PARTIAL` warning; the missing vendors stay `declared_bot`. Not for the scheduled CronJob.
- A signing secret (or previous secret) under 16 bytes fails the container build when it is a literal; from the
  environment it makes the store unusable (`STORE_SECRET_INVALID`: catalog without ranges, `catalog:status`
  `secret_invalid`) instead of failing every guarded request. The HMAC key is derived from the secret with the
  label `nowo_ai_guard.ranges.v1`. Memcached is not a supported shared pool (LRU eviction).

### Documentation

- CONFIGURATION: what the catalog without ranges means (spoof detection fails open, verification fails closed), and
  the shared ranges section (pool isolation, unsupported eviction policies and lifetimes, secret rotation, one
  CronJob with `concurrencyPolicy: Forbid`: the reverse-DNS lock is per node). `max_age_days` reworded: stale ranges
  keep verifying and only stop proving spoofs.

## [0.2.1] - 2026-12-21

### Added

- Reverse-DNS verification of catalog entries that publish no range feed (`rdns.enabled: false` by default; needs
  `decisions.store: dbal`). A claim of such an entry stays `declared_bot` with `RDNS_PENDING`, and its address is
  written as a candidate after the response (never a lookup, a database read or a lock on the request path, never in
  the Messenger message). `nowo:ai-guard:catalog:sync` and the new `nowo:ai-guard:rdns:verify` check the oldest
  candidates with forward-confirmed reverse DNS (PTR name ending with a catalog suffix at a label boundary, forward
  A / AAAA containing the address; at most 3 names), within `rdns.max_lookups` and `rdns.run_budget`. Verified
  addresses are stored in the ranges file as the source `rdns:<entry>` (at most `rdns.max_verified_per_entry`) and make
  a claim `verified_bot` with `RDNS_VERIFIED:<entry>` for `rdns.positive_ttl`; failures are remembered for
  `rdns.negative_ttl` as an HMAC of the entry and the address. Reverse DNS never makes a request `spoofed_bot`.
- At most `rdns.max_candidates_per_network` (default 4) candidates per entry and IPv4 /24 or IPv6 /64; an address
  already listed or with a fresh negative is not written again.
- New tables `ai_guard_rdns_candidate` (entry, address, network, first seen; purged after `rdns.candidate_ttl`, at most 24
  hours) and `ai_guard_rdns_negative` (keyed hash, entry, expiry), with read-only ORM mappings (attributes and XML).
- Built-in DNS client (`DnsResolver`, UDP with a TCP retry on truncation, the resolvers of `rdns.nameservers` or
  `/etc/resolv.conf`, answer id and question checked, name compression bounded) behind the new
  `ReverseDnsResolverInterface` port (`rdns.resolver` replaces it); port `RdnsCandidateStoreInterface`; event
  `AiRdnsVerified`; `catalog:sync --no-rdns`. A verify run holds a file lock next to the ranges file, so two runs never
  overlap (the second skips; `rdns:verify` exits 75); port `RdnsRunLockInterface`.
- Range formats `sail_toml` (a strict TOML subset; only the prefix sets of an `exhaustive = true` service named like
  the entry's User-Agent tokens; a document without one, or without `[[services]]`, is refused) and `cidr_text` (one address or CIDR per line), opt-in with `catalog.formats`
  (default `[prefixes_json]`). Same caps (1 MiB, 50 000 networks) and plausibility gate as `prefixes_json`.
- Simulator page (`ui.simulator: false` by default): what a User-Agent, address, method, host, path, route and
  allowlisted headers would be classified and decided as, without storing, counting or dispatching anything. Needs
  `security.manage_roles` and a CSRF token; 10 locales.

### Changed

- The catalog status shows a source in a format that is not read as `unsupported`.
- `nowo:ai-guard:purge` also deletes old reverse-DNS candidates and expired negatives, and every row of both tables
  while `rdns.enabled` is off (with `decisions.store: dbal`). It runs after the other purges; while `rdns.enabled` is
  off a missing reverse-DNS table counts as empty and logs a notice, with it on the purge fails.
- `rdns.max_lookups` is at least 3 (one PTR and its forward check).

## [0.2.0] - 2026-12-20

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
  `nowo:ai-guard:allowlist:compile`, to schedule every minute on every node. The file is written with mode 0640
  whatever the umask. The request path reads only the file, checks its stamp every `catalog.refresh_seconds`, reads
  it again at least every 60 seconds whatever the stamp (a new file can reuse an old one's inode, mtime and size) and
  keeps the last good snapshot when the file is broken (worker mode safe, no database query).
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
  `nowo_ai_guard` route loader, exempt from classification): rate limits for the whole site, counted first
  (`challenge.rate_limit.global_per_minute`, 600), and per client network (`per_minute`, 30, keyed hash of the /24
  or /48), in a cache pool (`cache_pool`: use a dedicated pool that drops expired items), single-use proof-of-work
  verification, then a pass cookie and a 303 to the return path, which must be a same-origin path (anything else
  goes to `/`).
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
- Appeals (`appeals.enabled: false` by default; needs `allowlist.database: true`): the 403 page and the challenge
  page link to a form at `appeals.path` (default `/_ai-guard/appeal/{reference}`, exempt from classification; the
  JSON 403 body gains an `appeal` member). The link signs the reference and the time it was shown, so the form opens
  only within `retention.decisions_days`. The message is plain text (control and bidirectional characters removed, at
  most `appeals.message_max`, default 1000 characters) and is always printed escaped; a contact e-mail is asked only
  with `appeals.collect_contact` (Q-AG2-6: off). Spam and abuse limits: a stateless form token signed with the
  reference and the visitor's network (one hour; a cross-site `Origin` / `Sec-Fetch-Site` is refused), the challenge
  provider's single-use proof of work, hourly limits per network (checked first) and per reference and for the site
  (counted only once the link, the form token and the proof of work are valid, so junk posts cannot use up the site
  quota) (`appeals.rate_limit`, keyed hashes in a cache pool), one open appeal per reference (later submissions are
  merged and counted), and `appeals.max_open`. The thank-you page is the same for every reference (no oracle); a status page
  shows the appeal sent from the visitor's own network and the admin's answer.
- Appeal queue and review in the admin pages (instance admins, Q-AG2-9): filters, keyset pager, the rules whose
  appeals were accepted more than 20 % of the time in the last 7 days, the appeal page (decision summary, whether the
  appellant's network is the decision's, the message as escaped preformatted text) and approve / reject in the
  deferred dialog with CSRF, a required answer (at most 500 characters, shown to the appellant) and the version shown
  (a change made meanwhile is refused). Approving can create a prefix allow entry for the appellant's network
  (source `appeal`, zone, `appeals.allow_days` capped by `allowlist.max_days`); never for a spoofed claim. When the
  appellant's network is not the decision's, "allow" starts unchecked. Audit
  actions `appeal.approve` / `appeal.reject`, `AiGuardAction` `appeals.view`, `appeal.view` and `appeal.decide`,
  events `AiAppealSubmitted` and `AiAppealResolved`.
- New table `ai_guard_appeal` (no address: the monthly prefix hash and the allow key only). `nowo:ai-guard:purge`
  closes open appeals older than `retention.appeals_days` (default 90, runtime setting) as expired, clearing the
  message and the contact, and deletes resolved ones after the same time.
- Personal data operations: port `AiGuardPersonalDataInterface` (count, export, erase by contact e-mail or by tenant;
  a tenant erasure also removes its allow entries, decisions and daily aggregates) and
  `nowo:ai-guard:personal-data {count|export|erase} --contact=<e-mail> | --tenant=<ref>`.
- Runtime settings `appeals.collect_contact`, `appeals.allow_days` and `retention.appeals_days`.

### Fixed

- The stored vendor ranges are read again at least every 60 seconds whatever the file stamp: a new ranges file that
  reused the inode, modification second and size of an older one could leave a worker on older ranges until the next
  change.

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
