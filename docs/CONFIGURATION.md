# Configuration

## Table of contents

- [Full reference](#full-reference)
- [Modes](#modes)
- [Zones](#zones)
- [Rules](#rules)
- [Allowlist](#allowlist)
  - [Database allow entries](#database-allow-entries)
- [Evidence scoring](#evidence-scoring)
- [Catalog and ranges](#catalog-and-ranges)
  - [Ranges shared across pods (0.3)](#ranges-shared-across-pods-03)
- [Range formats](#range-formats)
- [Reverse DNS](#reverse-dns)
- [Rate-limit counters](#rate-limit-counters)
- [Decisions and retention](#decisions-and-retention)
- [Privacy](#privacy)
- [Translations](#translations)
- [Doctrine](#doctrine)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
- [Host ports](#host-ports)
- [Admin pages](#admin-pages)
- [Challenge](#challenge)
- [Appeals](#appeals)

The tree is strict: an unknown key, an unknown class, purpose or band, an invalid pattern or a zone id outside
`[a-z0-9_]{1,64}` fails the container build. The actions `throttle` and `flag` are refused with a message naming the
release that brings them; `challenge` needs the zone to opt in (see [Challenge](#challenge)).

## Full reference

```yaml
nowo_ai_guard:
    enabled: true                 # registers the request listener
    mode: observe                 # off | observe | enforce: global ceiling (runtime setting)
    exempt_paths: []              # PCRE bodies never classified, e.g. ['^/health$', '^/assets/']
    zones: {}                     # see below; match order = declaration order
    allowlist:
        operators: []             # catalog operator ids, e.g. [acme]
        operator_groups: [search_engine]
        purposes: []              # e.g. [user_fetch]
        cidrs: []                 # your own monitors, e.g. ['192.0.2.0/24']
        database: false           # 0.2: allow entries managed in the pages / console (needs decisions.store: dbal)
        snapshot_path: '%kernel.project_dir%/var/ai_guard/allowlist.json'   # compiled entries of this node
        max_days: 90              # longest expiry of a database entry (1..365)
        prefix_key_secret: '%kernel.secret%'   # env-only; keys prefix entries; at least 32 bytes
    evidence_weights: {}          # code => weight (-3..3), replaces a detector's weight
    config_provider: ~            # service id: AiGuardConfigProviderInterface (runtime settings)
    tenant_resolver: ~            # service id: TenantResolverInterface
    tenant_policy_provider: ~     # service id: TenantPolicyProviderInterface
    catalog:
        file: ~                   # another catalog file of the ai-crawler-catalog format
        store: file               # 0.3: file (snapshot_path, one per node) or cache (shared by every pod, cache_pool)
        snapshot_path: '%kernel.project_dir%/var/ai_guard/ranges.json'   # store: file
        cache_pool: ~             # 0.3, store: cache: service id of a shared PSR-6 pool (e.g. a Redis pool)
        cache_key: nowo_ai_guard.ranges   # 0.3, store: cache: data item (≤ 53 chars); the marker is <key>.generation
        cache_secret: '%kernel.secret%'   # 0.3, store: cache, env-only: HMAC key of the shared value (≥ 16 bytes)
        cache_previous_secrets: []        # 0.3, store: cache, env-only: older keys still accepted on read (rotation)
        cache_max_bytes: 2097152          # 0.3, store: cache: larger shared values are refused (checked before decoding)
        max_age_days: 14          # older ranges keep verifying but no longer prove a spoof
        refresh_seconds: 5        # how often a worker checks the ranges stamp (file stat or shared marker)
        formats: [prefixes_json]  # 0.2.1: range formats read (prefixes_json, sail_toml, cidr_text)
        outbound:
            enabled: true         # env-only; false = air-gapped (catalog:import only)
            hosts: []             # env-only; default: the hosts of the catalog sources
            timeout: 10
            max_bytes: 1048576
            max_change_ratio: 0.5 # refuse a feed whose prefix count or covered address space changes by more than 50 %
    decisions:
        store: dbal               # dbal | none
        transport: terminate      # terminate | messenger
        sample_rate: 0.0          # share of plain allows stored as rows (runtime setting)
        event_sample_rate: 0.01   # share of unknown verdicts dispatched as events (runtime setting)
    retention:
        decisions_days: 30        # runtime setting
        aggregates_days: 400      # runtime setting
        allow_entries_days: 90    # runtime setting: expired / revoked allow entries are purged after this
        appeals_days: 90          # runtime setting: open appeals expire, resolved ones are deleted after this
        catalog_states_per_source: 50
    privacy:
        ip_hash_secret: '%kernel.secret%'   # env-only secret
        store_ua_excerpt: true    # 256 bytes of the User-Agent, bot classes only
    doctrine:
        entity_manager: ~         # default entity manager
        table_prefix: nowo_       # [a-z0-9_]{0,32}
        mapping: xml              # xml | attribute
    write_unit:
        max_attempts: 3           # replays after a deadlock / lock wait / serialization failure
    ui:
        enabled: false            # read-only admin pages (UiKit / FormKit); routes: type nowo_ai_guard
        path_prefix: /admin/ai-guard
        layout: ~                 # Twig layout of the pages (null: nowo_ui_kit.layouts.admin)
        per_page: 25              # 5..200
        simulator: false          # 0.2.1: the simulator page (needs security.manage_roles; stores nothing)
    security:                     # REQ-UI-002 house access pattern
        access_roles: [ROLE_ADMIN]    # view the pages
        manage_roles: [ROLE_ADMIN]    # change allow entries, zone modes and runtime settings
        access_checker: ~         # service id: AiGuardAccessCheckerInterface, or allow_all (demos only)
        allow_unauthenticated: false  # demos only; allow_all needs it
    audit:                        # trail of policy changes (0.2)
        auditkit: true            # use the audit bundle's action log when its recorder is registered
        sink: ~                   # service id: AiGuardAuditSinkInterface instead
        log_level: notice         # level of the default log sink (ai_guard channel)
    runtime:                      # nowo-tech/runtime-setting-contract, one entry per runtime setting
        mode: { source: env, key: ai_guard.mode, on_error: fallback }
        # zone_modes, sample_rate, event_sample_rate, decisions_days, aggregates_days, allow_entries_days, pass_ttl,
        # collect_contact, allow_days, appeals_days
    challenge:                    # 0.2: the challenge action; zones opt in with zones.<id>.challenge
        provider: altcha          # altcha (AltchaTypeBundle) | service id: ChallengeProviderInterface
        altcha_profile: ai_guard  # proof-of-work profile (declared by the bundle when the host has none)
        pass_ttl: 1800            # seconds, 60..86400 (runtime setting)
        secret: ~                 # env-only; signs the passes; required when a zone enables challenge; >= 32 bytes
        key_id: k1                # id of the current key, written in every pass
        previous: {}              # env-only; key id => secret of previous keys (accepted, never issued)
        path: /_ai-guard/challenge   # verify endpoint (POST, exempt from classification)
        rate_limit:
            per_minute: 30        # verify attempts per minute and client /24 or /48
            global_per_minute: 600   # verify attempts per minute for the whole site (counted first)
            cache_pool: cache.app # counters: a dedicated pool that drops expired items (see "Rate-limit counters")
    rdns:                         # 0.2.1: reverse-DNS check of entries without a range feed (needs decisions.store: dbal)
        enabled: false
        max_candidates: 5000      # addresses waiting for a check (the oldest are dropped first)
        max_candidates_per_network: 4   # per entry and IPv4 /24 or IPv6 /64, 1..100
        candidate_ttl: 86400      # seconds a waiting address is kept, 60..86400 (purged after)
        positive_ttl: 604800      # seconds a verified address counts, 3600..2592000
        negative_ttl: 3600        # seconds a failed address is not checked again, 60..86400
        lookup_timeout: 1.0       # seconds per lookup, 0.1..5
        max_lookups: 500          # DNS queries per run, 3..10000 (a PTR is one, a forward check two: A and AAAA)
        run_budget: 60            # seconds per run
        max_verified_per_entry: 1000   # verified addresses kept per entry (newest first)
        resolver: ~               # service id: ReverseDnsResolverInterface (default: the built-in DNS client)
        nameservers: []           # env-only; resolver addresses (at most 3; empty: /etc/resolv.conf)
    appeals:                      # 0.2: the appeal form of the 403 and challenge pages (needs allowlist.database)
        enabled: false
        path: /_ai-guard/appeal   # {path}/{reference} and {path}/{reference}/status (public, exempt)
        collect_contact: false    # ask for an optional contact e-mail (Q-AG2-6; runtime setting)
        allow_days: 30            # expiry of the allow entry an approval creates, capped by allowlist.max_days (runtime setting)
        message_max: 1000         # characters, 100..1000
        max_open: 1000            # new appeals are refused while this many are open
        rate_limit:               # per hour, keyed hashes in the pool (no address)
            per_prefix: 3         # per client /24 or /48
            per_reference: 3
            global: 100
            status_per_prefix: 60 # status page views
            cache_pool: cache.app # see "Rate-limit counters"; per_reference and global count only valid posts
```

## Modes

| Mode | Classifies | Records | Acts |
| --- | --- | --- | --- |
| `off` | no | nothing | never |
| `observe` | yes | aggregates + notable rows with `would_action` | never (an interrupting action becomes `log`) |
| `enforce` | yes | aggregates + notable rows | yes |

The effective mode of a request is the lowest of the global `mode`, the zone's `mode` and, for a tenant, the tenant
override. A zone's own `mode` defaults to `observe`: **set `mode: enforce` on every zone that must block.**

## Zones

```yaml
zones:
    docs:
        match:
            paths: ['^/docs(/|$)']   # PCRE bodies (any matches)
            route_globs: ['help_*']  # route-name globs
            hosts: ['docs.*']        # host globs, case-insensitive
        mode: enforce
        default_action: allow        # when no rule matches
        response: auto               # auto (JSON when the client prefers it) | html | json
        fail_closed: false           # env-only: block when classification fails (enforce only)
        allow_evidence_block: false  # only false in 0.1 (true is refused until the identity stage, 0.4)
        tenant_overridable: [allow, log, block]   # challenge too, once the zone opted in
        scoring: { prior: 0.05, medium_at: 0.5, high_at: 0.85 }
        challenge:                   # 0.2: opt-in per zone (enabled: false by default)
            enabled: false
            fallback: log            # log | block: requests that cannot show the interstitial
            status: 403              # 403 | 429
        evidence_action: ~           # log | challenge; null: challenge when challenge.enabled, else log
        rules: []
    default:                         # optional: requests no zone matched (off when not declared)
        mode: observe
```

A request belongs to the zone of its controller's `#[AiGuardZone('id')]` (method first, then class), otherwise to the
first zone whose matcher matches, otherwise to `default`. Paths in `exempt_paths`, `/_wdt` and `/_profiler`, and
sub-requests are never classified. An attribute naming an undeclared zone fails the build.

Path patterns (`paths`, `exempt_paths`) see the percent-decoded path, as the router does (`/%6Bb/x` is `/kb/x`).
Prefer `route_globs` or `#[AiGuardZone]` for zones that protect controllers: they follow the route the router picked,
whatever the spelling of the URL. A zone matched by `hosts` relies on the `Host` header, so set
`framework.trusted_hosts` (otherwise a client can name any host).

## Rules

```yaml
rules:
    - { when: { class: spoofed_bot }, action: block }
    - { when: { purpose: [training, archive], verified: true }, action: block }
    - { when: { class: suspected_automation, band: high }, action: block }
    - { when: { operator: acme, method: [GET, HEAD] }, action: log, dry_run: true }
```

First match wins. Every `when` key is optional, accepts a value or a list, and all given keys must match:

| Key | Values |
| --- | --- |
| `class` | `verified_bot`, `spoofed_bot`, `declared_bot`, `attributed_agent`, `suspected_automation`, `unknown` (`verified_agent` is reserved for signed agents, not produced in 0.1) |
| `purpose` | `training`, `search`, `user_fetch`, `agent`, `assistant_api`, `archive`, `ads`, `unknown` |
| `band` | `low`, `medium`, `high` |
| `operator`, `operator_group`, `entry` | catalog ids (`operator_group`: `ai`, `search_engine`, `archive`) |
| `verified` | `true` / `false` |
| `method` | HTTP methods |
| `tenant` | tenant references from your resolver |

Safety rules applied after the match: an evidence-only verdict (`suspected_automation`, `unknown`) that would be
blocked is logged instead (`evidence_downgrade`). The allowlist and tenant rules never apply to a spoofed crawler.

The `authenticated` condition and `allow_evidence_block: true` are refused when the container is built: the edge stage
runs before the firewall, so it cannot tell signed-in users apart. Both arrive with the identity stage (0.4).

## Allowlist

Checked before the zone rules: a match allows the request (`reason_code: allowlisted`). Search engines are allowlisted
by default (`operator_groups: [search_engine]`); set `operator_groups: []` to treat them like any crawler.
`cidrs` broader than /8 (IPv4) or /16 (IPv6) are refused.

### Database allow entries

`allowlist.database: true` adds entries managed in the admin pages and with `nowo:ai-guard:allowlist:*`, checked
after the configured allowlist and never for a spoofed claim:

| Kind | Value | Matches |
| --- | --- | --- |
| `prefix` | an address; stored only as HMAC-SHA256 of its /24 (IPv4) or /48 (IPv6) under `prefix_key_secret` | any verdict from that network |
| `operator` | a catalog operator id | verified claims of that operator |
| `cidr` | a network no wider than /8 or /16 | any verdict from that network |

Each entry has an optional zone and tenant, a reason, an expiry of 1 to `max_days` days, and a version (a revoke
shown at an older version is refused). One entry per kind, value, zone and tenant can be in force.

The request path never queries the database: each node reads `snapshot_path`, written atomically after every change
made on the node and by `nowo:ai-guard:allowlist:compile` (schedule it every minute on every node so changes made
elsewhere and expiries arrive). Workers check the file stamp every `catalog.refresh_seconds`, read the file again at
least every 60 seconds whatever the stamp (a new file can get back an old one's inode, mtime second and size), and
keep the last good snapshot when the file is broken. The file is written with mode 0640 whatever the umask: the web
server and the user that runs the compile command must share its group. The build fails when `prefix_key_secret` is a literal shorter than 32 bytes; an
environment value is checked when the first prefix entry is created or matched.

## Evidence scoring

Requests that no catalog token explains are scored: `score = sigmoid(logit(prior) + Σ weights)`, where only the
strongest signal of each correlation group counts. `medium_at` and `high_at` set the bands; `low` stays `unknown`.
Built-in evidence: `UA_CONFLICT` (tokens of two operators); your detectors add more (see
[USAGE.md](USAGE.md#evidence-detectors)). `evidence_weights` overrides a code's weight (-3..3).

## Catalog and ranges

The catalog data is read from the `nowo-tech/ai-crawler-catalog` package (or `catalog.file`). Ranges accepted by a
sync or an import are written atomically to `snapshot_path`; each worker re-reads it when its stamp changes (checked at
most every `refresh_seconds`) and at least every 60 seconds whatever the stamp. Ranges older than `max_age_days` keep
verifying the addresses they list (a claim from them is still `verified_bot`); they only stop proving spoofs (a claim
from elsewhere is `declared_bot`, not `spoofed_bot`). A feed
is refused when it is empty, has a network broader than /8 (IPv4) or /16 (IPv6), or changes its prefix count by more
than `max_change_ratio`.

While no ranges are stored (before the first sync, a missing file), and while the stored ranges cannot be read and the
worker has no earlier snapshot, the catalog is served **without ranges**: a claimed crawler is `declared_bot`, never
`verified_bot` and never `spoofed_bot`. So spoof detection fails **open** (a forged user agent is not blocked as a
spoof; rules on `declared_bot` still apply) and verification fails **closed** (a real crawler is not `verified_bot`,
so rules that allow only verified bots do not let it through). A worker that already has a snapshot keeps it.

### Ranges shared across pods (0.3)

With `store: file` every node has its own `ranges.json`, so the sync must run on every node. On Kubernetes (pods
without a shared volume, the refresh running in one worker or CronJob) set `store: cache` and point `cache_pool` at a
cache pool every pod reaches:

```yaml
framework:
    cache:
        pools:
            cache.ai_guard:
                adapter: cache.adapter.redis
                provider: '%env(AI_GUARD_REDIS_DSN)%'
                # no default_lifetime: the ranges must not expire between two syncs
                # a dedicated Redis database (or ACL user) with maxmemory-policy noeviction

nowo_ai_guard:
    catalog:
        store: cache
        cache_pool: cache.ai_guard
        cache_secret: '%env(AI_GUARD_RANGES_SECRET)%'   # optional; default kernel.secret
```

- **The pool is security-relevant.** Whoever can write it decides which addresses are `verified_bot` on every pod.
  Use a dedicated Redis database or an ACL user that only the application reaches, never a database shared with
  other applications. Every stored value is signed (HMAC-SHA256 over generation and document, keyed by
  `cache_secret`, default `kernel.secret`, at least 16 bytes like every `cache_previous_secrets` entry; the HMAC key
  is derived from it with the label `nowo_ai_guard.ranges.v1`); a value with a missing or wrong signature, larger than `cache_max_bytes`,
  holding a network broader than /8 (IPv4) or /16 (IPv6) is refused like an unreadable file (each pod keeps its last
  good copy), and sources that are not in the catalog (a catalog range source, or the `rdns:` source of a catalog
  entry) are dropped. **Unsupported:** eviction policies that can drop the items (`allkeys-lru`, `allkeys-lfu`,
  `allkeys-random`, `volatile-*` with a TTL), a `default_lifetime` on the pool, and a Redis database shared with other
  applications or flushed by them.
- **Rotating `cache_secret`.** Deploy the new secret with the old one in `cache_previous_secrets` (every pod then
  accepts both), run a full `catalog:sync` (it signs with the new secret), then remove the old one. Changing the secret
  without that step makes every pod keep its last good copy (and new pods start without ranges) until the next full
  sync.

- **Why a cache pool** (not a table): the ranges are one document read on every pod, written by one refresher. A
  PSR-6 pool on Redis (or the PDO adapter on the host's database) gives an atomic single-key write and a
  cheap single-key read, with no schema or migration and no dependency on the decision tables
  (`decisions.store: none` keeps working). Any `Psr\Cache\CacheItemPoolInterface` service is accepted; a filesystem or
  APCu pool is per pod and shares nothing. **Memcached is not supported**: it evicts by LRU whatever the
  configuration, so the items can vanish between two syncs.
- **What is written.** The refresh (`catalog:sync`, `catalog:import`, the reverse-DNS run) writes **one** item
  `<cache_key>` holding the generation, its signature and the whole ranges document (the JSON of `ranges.json`), then
  the small marker `<cache_key>.generation`. The generation is `<unix microseconds, 16 digits>-<16 hex of the SHA-256
  of the document>`: an opaque stamp that pods only compare for equality (the writers' clocks need not agree). No
  local file is written.
- **How a pod reads.** Each worker keeps its own compiled snapshot in memory. At most every `refresh_seconds` it reads
  the marker (one small GET); only when the marker changed (and at least every 60 seconds) it reads the data item and
  recompiles, and only when the content changed it replaces the snapshot as a whole. Between two checks a request
  reads nothing from the pool.
- **Shared store unreachable.** A pod that has a snapshot keeps its last good copy and logs a warning on the
  `ai_guard` channel with the error code (`SNAPSHOT_UNAVAILABLE`) and the exception class only, never the pool's
  message. Symfony's adapters report a server that is down as a miss, so once a pod has read a generation a miss
  counts as unavailable too (a flushed or evicted pool does not wipe the pods' ranges; they are replaced by the next
  sync and, after `max_age_days`, stop proving spoofs while they still verify). A pod that never read a generation
  (started while the pool was empty or down) serves the catalog without ranges, as with a missing file (above). A
  refresh that cannot write fails with `SNAPSHOT_UNWRITABLE` (exit code 1) and changes nothing.
- **After a flush or an eviction.** The writers never publish part of the set over a lost copy. Data missing while its
  marker remains (an eviction of the data item) is `SNAPSHOT_UNAVAILABLE` for the partial writers; both items missing
  (never synced, or flushed) is "nothing stored". In both cases, and over a refused value (e.g. a secret change
  without rotation), `catalog:sync --source`, `catalog:import`, the reverse-DNS run and a full sync with a failed feed
  refuse (`SNAPSHOT_EMPTY` or `SNAPSHOT_UNAVAILABLE`, exit code 1); only a full `catalog:sync` whose feeds all succeed
  publishes again (the reverse-DNS verifications of the lost copy are earned again by later runs).
  **Recovery:** run a full `nowo:ai-guard:catalog:sync`; pods pick the new generation up at their next check.
- **`catalog:status`** prints the shared state and exits 1 unless it is `ok`: `empty` (nothing stored),
  `marker_missing` (data without its marker), `lost` (data evicted while its marker remains, or the pool down),
  `refused` (signature, size or networks), `secret_invalid` (secret under 16 bytes from the environment; a literal one
  fails the build) and `partial` (a supported source has no ranges). Use it as the probe or alert that triggers the
  full sync.
- **A feed is down while the pool is empty** (opt-in escape hatch): `catalog:sync --allow-partial` (full sync only)
  publishes the vendors whose feed answered and logs a warning (`SNAPSHOT_PARTIAL`); the vendors whose feed failed
  have no ranges, so their claims stay `declared_bot` (never `verified_bot`, never `spoofed_bot`) and status shows
  `partial` until a sync fetches them. It applies only to a genuinely empty store (status `empty`: no data, no
  marker); over a `lost` or `refused` copy it refuses like a sync without it, and only a complete full sync
  republishes. It is a **one-shot operator action**: run it by hand, never in the scheduled CronJob (the command
  prints that warning). Without the option such a sync refuses.
- **Two refreshers at once** each write a complete value (data, then marker); the last data write is what every pod
  reads, never a mix. As with the file, the two runs do not merge: a `--source` sync or a reverse-DNS run at the same
  time as a full sync can lose the other run's update until the next run. The reverse-DNS `flock` (below) is per pod
  and does not stop two pods from overlapping: run `catalog:sync` (which runs the reverse-DNS check after it) or
  `catalog:sync` then `rdns:verify` sequentially in **one** CronJob with `concurrencyPolicy: Forbid`, and no other
  refresher. `snapshot_path`'s directory is still used for that lock file.

## Range formats

`catalog.formats` lists the range formats the sync reads (0.2.1). The default is `[prefixes_json]`, so an upgrade
changes nothing; a source in a format that is not listed shows as `unsupported` and is skipped with
`FORMAT_NOT_SUPPORTED`.

| Format | Body |
| --- | --- |
| `prefixes_json` | a JSON object with a `prefixes` list of `ipv4Prefix` / `ipv6Prefix` |
| `sail_toml` | a SAIL document: `[[prefix_sets]]` (`name`, `ipv4_prefixes`, `ipv6_prefixes`) and `[[services]]` (`name`, `exhaustive`, `prefix_sets`) |
| `cidr_text` | one address or CIDR per line; `#` starts a comment |

SAIL is read with a strict TOML subset (comments, tables, arrays of tables, strings, booleans, numbers, dates as text,
arrays two levels deep): inline tables, multi-line strings and duplicate keys refuse the document. Only the prefix sets
of a service whose name is one of the entry's User-Agent tokens and that says `exhaustive = true` are read, because only
a complete list can prove a spoof; a document without such a service, also one without `[[services]]`, is refused.
Table names made only of digits are refused as well. Every format has the same caps as `prefixes_json` (1 MiB body, 50 000 networks) and goes
through the same plausibility gate.

## Reverse DNS

Some operators publish no ranges and document reverse DNS instead (`verification.dns_suffixes` in the catalog). With
`rdns.enabled: true` (0.2.1, off by default) a claim of such an entry stays `declared_bot` with the evidence
`RDNS_PENDING`, and its address is written as a candidate after the response is sent (`kernel.terminate`, never in the
Messenger message), unless it is already listed, failed the check within `negative_ttl`, or its network (IPv4 /24,
IPv6 /64) already has `max_candidates_per_network` candidates of the entry. The request path does no DNS lookup, no database read and takes no lock.

`nowo:ai-guard:catalog:sync` (unless `--no-rdns`, `--source` or `--dry-run`) and `nowo:ai-guard:rdns:verify` check the
oldest candidates with forward-confirmed reverse DNS: the PTR name must end with one of the entry's suffixes at a label
boundary (catalog suffixes are compared in lower case without edge dots; a suffix of one label never matches), and
its A / AAAA records must contain the address. At most 3 PTR names per address are followed. A run stops
at `max_lookups` DNS queries (a PTR is one query, a forward check two: A and AAAA) or after `run_budget` seconds; the rest waits for the next run. Each lookup has
`lookup_timeout` seconds across the resolvers. A verified address is written to the ranges file as the synthetic
source `rdns:<entry>` with its verification time, so every worker reads it from memory; for `positive_ttl` seconds a
claim from that address is `verified_bot` with `RDNS_VERIFIED:<entry>`. A failed check (also a timeout or an error) is
remembered for `negative_ttl` seconds as a keyed hash of the entry and the address (`privacy.ip_hash_secret`). An address
outside the verified set is never `spoofed_bot`: reverse DNS can be missing for legitimate traffic.

A run holds a lock (`flock` on `<catalog.snapshot_path>.rdns.lock`), so a scheduled `rdns:verify` and a
`catalog:sync` on the same node never overlap: the second one prints that it skipped (`rdns:verify` exits 75, the sync
keeps its own exit code). The lock is per node (also with `catalog.store: cache`): across pods, run them in one CronJob
with `concurrencyPolicy: Forbid` (see [Ranges shared across pods](#ranges-shared-across-pods-03)).

Schedule `nowo:ai-guard:rdns:verify` every few minutes and `nowo:ai-guard:purge` daily; the purge deletes candidates
older than `candidate_ttl` and expired negatives. `rdns.resolver` replaces the built-in DNS client (UDP, TCP on
truncation, the resolvers of `nameservers` or `/etc/resolv.conf`).

## Rate-limit counters

The verify endpoint (`challenge.rate_limit`) and the appeal form (`appeals.rate_limit`) count in a PSR-6 pool under
keyed hashes (no address). Every new client network adds an item, so give them a dedicated pool that drops expired
items and is shared by every node: Redis (keys expire with their TTL) or, on a single node, APCu. Avoid the default
`cache.app` when it is a filesystem pool: expired items stay on disk until `cache:pool:prune`.

```yaml
framework:
    cache:
        pools:
            cache.ai_guard_rate_limiter:
                adapter: cache.adapter.redis   # or cache.adapter.apcu on a single node
                default_lifetime: 3600
nowo_ai_guard:
    challenge:
        rate_limit: { cache_pool: cache.ai_guard_rate_limiter }
    appeals:
        rate_limit: { cache_pool: cache.ai_guard_rate_limiter }
```

`challenge.rate_limit.global_per_minute` caps the verify attempts of the whole site and counts before the per-network
limit, so an attacker rotating networks (IPv6 /48s) cannot get past it and creates at most that many counters a
minute; while it refuses, visitors who already hold a pass are not affected. The appeal form checks the per-network
limit first and counts the per-reference and site limits only for posts with a valid link, form token and proof of
work. The proof-of-work bundle's challenge endpoint (`/_nowo/altcha/challenge`) is not limited by this bundle; see
[SECURITY.md](SECURITY.md#limits-dos-and-timeouts).

## Decisions and retention

- `store: dbal` writes rows and aggregates through the bundle's connection; `none` keeps nothing.
- `transport: terminate` writes after the response is sent; `messenger` dispatches a `RecordAiGuardDecision` message
  on `kernel.terminate` (route it to an async transport). A redelivered message never duplicates a row.
- A row is stored for every notable decision (anything but a plain allow) and for `sample_rate` of the allows.

## Privacy

See [PRIVACY.md](PRIVACY.md). `ip_hash_secret` must be a secret from the environment; rotating it starts new hash
series.

## Translations

Every text is in the domain `NowoAiGuardBundle`, in 10 locales: `ca`, `de`, `en`, `es`, `eu`, `fr`, `gl`, `it`, `nl` and
`pt`. The page uses the locale of the request; a text missing in it comes from the `fallbacks` of your translator.

To change a text, write only the keys you change in `translations/NowoAiGuardBundle.<locale>.yaml` of the host application.
Your value wins; every other key keeps the text of the bundle:

```yaml
# translations/NowoAiGuardBundle.en.yaml
ai_guard:
    blocked:
        title: 'Automated access is not allowed'
```

Keep the placeholders (`%max%`, `%date%`, …) of the text you replace. A locale the bundle does not ship works the same
way: add the file with every key. Then run `php bin/console cache:clear`, and
`php bin/console debug:translation <locale> --domain=NowoAiGuardBundle` lists the texts in use.

## Doctrine

`entity_manager` selects the manager (and its connection) for the tables; `table_prefix` applies to tables and
indexes; `mapping` picks XML (default; no attribute scanning of the bundle) or attributes.

## Runtime settings (REQ-RUNTIME-004)

`AiGuardSettings::DECLARED` lists the settings a host may manage at runtime (for example from a database settings
screen) through `config_provider`; everything else is configuration only (env-only keys are marked above).

| Key | Type | Default | Secret | Env-only |
| --- | --- | --- | --- | --- |
| `mode` | `off` / `observe` / `enforce` | `observe` | no | no (exception, see below) |
| `zone_modes` | map zone id → mode | `{}` (configured modes) | no | no (exception, see below) |
| `decisions.sample_rate` | float 0..1 | `0.0` | no | no |
| `decisions.event_sample_rate` | float 0..1 | `0.01` | no | no |
| `retention.decisions_days` | int 1..365 | `30` | no | no |
| `retention.aggregates_days` | int 1..3650 | `400` | no | no |
| `retention.allow_entries_days` | int 1..365 | `90` | no | no |
| `challenge.pass_ttl` | int 60..86400 | `1800` | no | no |
| `appeals.collect_contact` | bool | `false` | no | no |
| `appeals.allow_days` | int 1..365 | `30` | no | no |
| `retention.appeals_days` | int 1..365 | `90` | no | no |
| `allowlist.prefix_key_secret` | string, 32 bytes or more | `kernel.secret` | yes | yes |
| `catalog.cache_secret` | string, 16 bytes or more | `kernel.secret` | yes | yes |
| `catalog.cache_previous_secrets` | list of strings | `[]` | yes | yes |
| `privacy.ip_hash_secret` | string | `kernel.secret` | yes | yes |
| `challenge.secret` | string, 32 bytes or more | none | yes | yes |
| `challenge.previous` | map key id → string | `{}` | yes | yes |
| `catalog.outbound.enabled` | bool | `true` | no | yes |
| `catalog.outbound.hosts` | list of hosts | hosts of the sources | no | yes |
| `catalog.outbound.timeout`, `.max_bytes`, `.max_change_ratio` | numbers | `10`, `1048576`, `0.5` | no | yes |
| `catalog.cache_max_bytes` | int | `2097152` | no | yes |
| `zones.<id>.fail_closed` | bool | `false` | no | yes |
| `challenge.rate_limit.*`, `appeals.rate_limit.*` | numbers, pool id | see [Full reference](#full-reference) | no | yes |
| `allowlist.max_days` | int 1..365 | `90` | no | yes |
| `rdns.nameservers` | list of addresses | `[]` | no | yes |
| `security.*` | roles, service id, bool | see [Full reference](#full-reference) | no | yes |
| every other key | | | no | yes |

An env-only key is read when the container is built (or its `%env()%` value when the process starts). No provider and no
page changes it, and no secret is ever a runtime setting.

**`mode` and `zone_modes` are a named exception.** They decide whether the guard blocks, so they are security controls,
which normally are env-only. The owner of the bundle decided on 2026-12-30 that they stay switchable at runtime: turning
a zone to `observe` during an incident must not need a deploy. The limits of the exception:

- the default `source` is `env`: nobody changes them at runtime until you set another source or a `config_provider`;
- a change from the pages needs `security.manage_roles`, is refused when the value changed since the form was shown, and
  is written to the [audit trail](USAGE.md#audit-trail);
- `mode` is a ceiling: a zone never gets a stricter mode than the global one;
- a stored value that is not a known mode or zone is refused. Then, while nothing is stored, and when the
  source fails, the **configured** modes apply. So configure the strictest mode you want to fall back to: with
  `mode: observe` in the configuration and `enforce` set at runtime, a source that fails means `observe`.

To close the exception, keep `runtime.mode.source` and `runtime.zone_modes.source` at `env` (the default) and set no
`config_provider`, because yours replaces both.

Values are clamped. The provider is called on every classified request: it must answer from memory (cache what it
reads; no query on the hot path). If it throws, the configured values apply to the request (modes included) and the
error is logged.

Since 0.2 the bundle can read and write them through `nowo-tech/runtime-setting-contract` itself: set
`runtime.<setting>.source` to `db` or `db_then_env` (default `env`: the configured value only) and register the
contract's bundle with a source (and a writer to change values from the pages). The contract memoises per request
and checks its version token every `version_ttl` seconds, so a change reaches every worker within that time without a
query per request. `on_error: fallback` (default) keeps the configured value when the source fails. While nothing is
stored for a key, the configured value applies, with `db` as with `db_then_env`: in this bundle both behave the same.

Each of the four `retention.*_days` settings deletes data, so it is stricter. When its value is invalid (not a number, out of range) or
its source cannot be read, `nowo:ai-guard:purge` deletes nothing for that key, whatever `on_error` says. It logs an error
with the key, runs the other retentions and exits with code 1 (`RETENTION_UNUSABLE`); the pages show the configured
value. A `config_provider` that returns a number of days out of range has the same effect. When the whole provider fails
(it throws, or another setting with `on_error: fail_closed` cannot be read), no retention is known, so the purge deletes
nothing by retention: the stored one may be longer than the configured one.

`config_provider` still replaces all of this. Without a writer the settings and zone mode pages are read-only (Q-AG2-10)
and say how to change the values.

## Host ports

| Key | Interface | Default |
| --- | --- | --- |
| `config_provider` | `Domain\Port\AiGuardConfigProviderInterface` | the configured values |
| `tenant_resolver` | `Domain\Port\TenantResolverInterface` | no tenant |
| `tenant_policy_provider` | `Domain\Port\TenantPolicyProviderInterface` | the instance policy for every tenant |

See [USAGE.md](USAGE.md#tenants).

## Admin pages

`ui.enabled: true` registers the admin pages under `ui.path_prefix` (overview, decisions, decision, zones, zone,
settings, catalog, with `allowlist.database` the allowlist, and with `ui.simulator` the simulator); import them once with `resource: .` and `type: nowo_ai_guard` in your routes. The build fails without
UiKit, FormKit, TwigBundle, SecurityBundle (unless `security.allow_unauthenticated`), `framework.form`, the
translator or `framework.csrf_protection`.

Access (REQ-UI-002): every page asks `AiGuardAccessCheckerInterface::can(actor, action, tenant)` and then dispatches
`nowo_ai_guard.access_check` (`AiGuardAccessCheckEvent`: `grant()` / `deny()`, with the actor, the action, the tenant
and the record id). The default checker grants view actions to `security.access_roles` and change actions to
`security.manage_roles` (role hierarchy applied); role holders are instance admins and see every tenant. To scope
admins to a tenant, set `security.access_checker` to your checker or listen to the event: the decision page passes the
decision's tenant, the list the tenant of its filter. Nobody signed in is denied unless `allow_unauthenticated`
(actor `anonymous`, no roles; with `access_checker: allow_all` everybody passes — demos only). Protect the prefix with
your firewall as well.

Changes (new and revoked allow entries, zone modes, settings) need `security.manage_roles`, post a CSRF token, are
refused when the value changed since the form was shown, and are checked again with the tenant of the entry. They
open in deferred dialogs (UiKit remote form dialog); the same URLs serve full pages without JavaScript. Every change is
recorded with its actor: see [the audit trail](USAGE.md#audit-trail).

The simulator (`ui.simulator: true`, 0.2.1) needs `security.manage_roles`, because it shows how every rule treats any
request. See [USAGE.md](USAGE.md#simulator).

## Challenge

A zone opts in with `challenge.enabled: true` (Q-AG2-1); `challenge.secret` is then required. In that zone:

- `challenge` is valid in `rules`, `default_action` and `tenant_overridable` (anywhere else it fails the build);
- an evidence-only verdict that a rule would block becomes a challenge (`evidence_action`, `log` to keep 0.1);
- a rule with `action: challenge` that only matches verified classes (`verified: true`, or only `verified_bot` /
  `verified_agent`) fails the build: verified operators are never challenged.

At run time, only in `enforce` (`observe` records `would_action: challenge`): a request with a valid pass for the zone
is allowed (`challenge_passed`); a `GET` or `HEAD` that answers HTML (`response: html`, or `auto` when the client does
not prefer JSON) gets the interstitial; anything else gets `challenge.fallback`. A verified bot is logged
(`verified_no_challenge`), a spoofed claim blocked (`challenge_refused`).

The pass is bound to the client's /24 or /48 network, the User-Agent and the zones, and lasts `challenge.pass_ttl`
(Q-AG2-5). To rotate the key, deploy the new secret under a new `key_id` and move the old one to `previous`; remove it
once `pass_ttl` has passed.

With `provider: altcha` the build also needs the proof-of-work form bundle (Q-AG2-2), its replay protection
(`nowo_altcha_type.replay_protection.enabled`, the default) and `symfony/asset`; `symfony/rate-limiter` is needed with
any provider. Use a shared cache pool and `symfony/lock` for the proof-of-work bundle on several nodes
(`replay_protection.require_lock: true`), so a solution cannot be used twice on two nodes.

## Appeals

With `appeals.enabled: true` the 403 page and the challenge page link to `{appeals.path}/{reference}?t=<token>`; the
JSON 403 body carries the same link as `appeal`. The token signs the reference and the time the page was shown, so
the form opens only within `retention.decisions_days`. The build fails without `allowlist.database: true` (an approval
creates a database allow entry), TwigBundle, `symfony/form`, `symfony/rate-limiter` or the challenge provider (the
proof-of-work form bundle with `challenge.provider: altcha`, its replay protection and `symfony/asset`).

A submission is refused (in this order) over the hourly limit of its network, without a valid link token, without
the form token of the page (signed with the reference and the visitor's /24 or /48, one hour) or from another site,
without a valid single-use proof of work, over the hourly limits of the reference or the site (counted only here, so
junk posts cannot use them up), with an empty or too long message or an invalid contact, and while `max_open` appeals
are open. One appeal per reference is
open at a time: later submissions are merged into it (`submissions` counts them). Every key and counter is an HMAC
under `allowlist.prefix_key_secret`.

The review pages are under `ui.path_prefix` (`/appeals`); deciding needs `security.manage_roles` (instance admins,
Q-AG2-9) and a host checker sees `appeals.view`, `appeal.view` and `appeal.decide` with the appeal's tenant. When the
appellant's network is not the decision's (for example a shared link), the approve form starts with "allow" unchecked.
