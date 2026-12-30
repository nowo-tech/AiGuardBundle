# Upgrading

## Table of contents

- [Unreleased](#unreleased)
- [To 0.3.1](#to-031)
- [To 0.3.0](#to-030)
- [To 0.2.1](#to-021)
  - [Reverse-DNS tables](#reverse-dns-tables)
  - [Range formats](#range-formats)
  - [Simulator](#simulator)
- [To 0.2.0](#to-020)
  - [Decision reference column](#decision-reference-column)
  - [Admin pages](#admin-pages)
  - [Database allow entries](#database-allow-entries)
  - [Runtime settings and audit trail](#runtime-settings-and-audit-trail)
  - [Challenge action](#challenge-action)
  - [Appeals](#appeals)
  - [Breaking changes in 0.2.0](#breaking-changes-in-020)
- [To 0.1.0](#to-010)
  - [First release](#first-release)
  - [Tables](#tables)
  - [Configuration](#configuration)
  - [Breaking changes](#breaking-changes)

## Unreleased

## To 0.3.1

From **0.3.0**:

```bash
composer update nowo-tech/ai-guard-bundle
```

Nothing to change, unless you override a template, register the message handler yourself, read settings at runtime
or set a retention from an environment variable:

- **`runtime.<setting>.source: db`**: while no value is stored for a setting, the value of your configuration applies.
  Check before you deploy that `mode`, `retention.*`, `challenge.pass_ttl`, `decisions.*` and `appeals.*` hold the values
  you want. A stored value still wins.
- **A retention out of its range** (stored, from an environment variable, or from your `config_provider`) used to be
  replaced or clamped; now the purge deletes nothing for that key, logs an error and exits with code 1. Fix the value to purge again.
- **A settings provider that fails** during `nowo:ai-guard:purge`: the purge used the configured retention; now it deletes
  nothing by retention, logs an error and exits with code 1. Run it again when the provider answers.
- `Purger::purge()` also returns `skipped`, the list of retention settings it could not use (empty: all were used).
- **Your own `appeal.html.twig` or `challenge.html.twig`** in `templates/bundles/NowoAiGuardBundle/` keeps the old field by
  field form. It still works. To show the fields your form type extensions add, copy the loop over the children of the
  form from the bundle's file, and end the form with `{{ form_end(form) }}`
  ([TEMPLATES.md](TEMPLATES.md#overrides)).
- **A `messenger.message_handler` tag for `RecordAiGuardDecisionHandler`** in your services: remove the tag **and keep
  `autoconfigure: true`** on the definition, because Symfony reads the attribute of the class only then. Without both,
  no handler exists and every message fails. A tag you leave on a definition with the bundle's own service id
  (the class name) is harmless: the message is still handled once. A **second service of the class under another id**
  is not: both run, and a decision stored without a row is counted twice. Remove that service.
  `php bin/console debug:messenger` lists the handler for each bus; with several buses it appears once per bus, as
  before.

## To 0.3.0

From **0.2.1**:

```bash
composer update nowo-tech/ai-guard-bundle
```

Nothing to change: `catalog.store` defaults to `file`, which behaves as before. To share the ranges across pods
(Kubernetes without a shared volume), define a cache pool every pod reaches and set:

```yaml
nowo_ai_guard:
    catalog:
        store: cache
        cache_pool: cache.ai_guard   # e.g. framework.cache.pools.cache.ai_guard on Redis, without default_lifetime
```

Then run one refresher instead of one per node: `nowo:ai-guard:catalog:sync` (and `nowo:ai-guard:rdns:verify` after
it, sequentially) in one CronJob with `concurrencyPolicy: Forbid`; the reverse-DNS run lock is still a file on the
node and does not span pods. The first sync after the switch must be a **full** sync whose feeds all succeed (the pool
starts empty; `--source`, `catalog:import` and the reverse-DNS run refuse with `SNAPSHOT_EMPTY` until then); before it,
pods serve the catalog without ranges, as on a fresh install. The old `ranges.json` files are no longer read and can be
deleted.

The shared value is signed with `catalog.cache_secret` (default `kernel.secret`, at least 16 bytes: set
`cache_secret` if your `kernel.secret` is shorter). Give the pool a dedicated Redis database or ACL user with
`maxmemory-policy noeviction` and no `default_lifetime` (see CONFIGURATION, "Ranges shared across pods").

For every store, a stored ranges document is now checked like a feed: a network broader than /8 (IPv4) or /16 (IPv6)
refuses it, and sources that are no longer in the catalog are dropped when it is read. A refused `ranges.json` (file
store) keeps each worker on its last good snapshot, and `catalog:sync` then fails with `SNAPSHOT_UNREADABLE` (it does
not overwrite a file it cannot read): delete the file and run a full sync. With the shared store a full sync replaces
a refused value.

With `catalog.store: cache`, a `cache_secret` (or `kernel.secret`) or a `cache_previous_secrets` entry shorter than 16
bytes fails the container build when it is a literal; one from the environment makes every pod serve the catalog
without ranges and `catalog:status` exit 1 (`secret_invalid`) instead of failing requests.

## To 0.2.1

Reverse DNS, the new range formats and the simulator are off by default. One thing changes for every host with
`decisions.store: dbal` (the default): `nowo:ai-guard:purge` now also purges the two reverse-DNS tables below, so they
are required whether or not `rdns.enabled` is on. Deploy the migration before the code.

### Reverse-DNS tables

Two tables are added (they are mapped whether or not `rdns.enabled` is on, so `doctrine:migrations:diff` creates
them). While `rdns.enabled` is off, a purge that finds them missing logs a notice and still runs the other purges;
with it on, a missing table fails the purge and the commands. Generate your migration from the mapping; on MySQL it
amounts to:

```sql
CREATE TABLE nowo_ai_guard_rdns_candidate (
    entry_id VARCHAR(64) NOT NULL,
    address VARCHAR(45) NOT NULL,
    network VARCHAR(64) NOT NULL,
    first_seen DATETIME NOT NULL,
    INDEX nowo_ai_guard_rdns_candidate_seen_idx (first_seen),
    INDEX nowo_ai_guard_rdns_candidate_network_idx (entry_id, network),
    PRIMARY KEY (entry_id, address)
);
CREATE TABLE nowo_ai_guard_rdns_negative (
    addr_hash CHAR(64) NOT NULL,
    entry_id VARCHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX nowo_ai_guard_rdns_negative_expires_idx (expires_at),
    PRIMARY KEY (addr_hash)
);
```

The identifier columns use the exact binary collation on MySQL and MariaDB, as the other tables do. Then:

```yaml
# config/packages/nowo_ai_guard.yaml
nowo_ai_guard:
    rdns:
        enabled: true
        # nameservers: ['%env(csv:AI_GUARD_RDNS_NAMESERVERS)%']   # optional; default /etc/resolv.conf
```

Schedule `php bin/console nowo:ai-guard:rdns:verify` every few minutes (or rely on the daily `catalog:sync`) and keep
`nowo:ai-guard:purge` daily: it now deletes candidates older than `rdns.candidate_ttl` (24 hours at most). The verified
addresses live in the ranges file (`catalog.snapshot_path`), so on several nodes run the check on every node, as the
sync. Entries of the installed catalog that publish ranges are not affected. To turn the check off again, set `enabled: false`: the next
purge deletes every candidate and negative left in the tables.

### Range formats

`catalog.formats` (default `[prefixes_json]`) adds `sail_toml` and `cidr_text`. A source in a format that is not listed
keeps showing in the catalog status, now as `unsupported`:

```yaml
nowo_ai_guard:
    catalog:
        formats: [prefixes_json, sail_toml]
```

A host `catalog.file` may name `cidr_text` sources; the installed catalog package lists `prefixes_json` and
`sail_toml` ones.

### Simulator

```yaml
nowo_ai_guard:
    ui:
        enabled: true
        simulator: true
```

The page is `{ui.path_prefix}/simulator` and needs `security.manage_roles`. The routes are loaded by the existing
`type: nowo_ai_guard` import; nothing else to change.

## To 0.2.0

### Decision reference column

`nowo_ai_guard_decision` gains `reference` CHAR(10) NULL with the index `nowo_ai_guard_decision_reference_idx`
(the decision search of the admin pages). Generate your migration from the mapping (`doctrine:migrations:diff`); it
amounts to:

```sql
ALTER TABLE nowo_ai_guard_decision ADD reference CHAR(10) DEFAULT NULL;
CREATE INDEX nowo_ai_guard_decision_reference_idx ON nowo_ai_guard_decision (reference);
```

Rows written from 0.2 on carry the reference. Fill it for the rows stored by 0.1 (at most `retention.decisions_days`
old) once, after the migration; the command is idempotent and can be interrupted:

```bash
php bin/console nowo:ai-guard:decisions:backfill-reference
```

Deploy the migration before the code: 0.2 writes the column.

### Admin pages

Off by default. To use them, install the house UI bundles and import the routes:

```bash
composer require nowo-tech/ui-kit-bundle nowo-tech/form-kit-bundle symfony/form symfony/security-csrf
```

```yaml
# config/packages/nowo_ai_guard.yaml
nowo_ai_guard:
    ui:
        enabled: true
    security:
        access_roles: [ROLE_ADMIN]

# config/routes/nowo_ai_guard.yaml
nowo_ai_guard:
    resource: .
    type: nowo_ai_guard
```

### Database allow entries

Off by default. With `allowlist.database: true` (and `decisions.store: dbal`) the bundle maps the table
`nowo_ai_guard_allow_entry`. Generate your migration from the mapping (`doctrine:migrations:diff`); on MySQL it
amounts to (binary collations on the exact-match columns, as for the other tables):

```sql
CREATE TABLE nowo_ai_guard_allow_entry (
    id VARCHAR(36) NOT NULL,
    kind VARCHAR(16) NOT NULL,
    value VARCHAR(64) NOT NULL,
    zone VARCHAR(64) DEFAULT NULL,
    tenant_ref VARCHAR(128) DEFAULT NULL,
    reason VARCHAR(255) NOT NULL,
    source VARCHAR(16) NOT NULL,
    appeal_id VARCHAR(36) DEFAULT NULL,
    created_by VARCHAR(128) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME DEFAULT NULL,
    revoked_by VARCHAR(128) DEFAULT NULL,
    version INT NOT NULL,
    active_key CHAR(64) DEFAULT NULL,
    UNIQUE INDEX nowo_ai_guard_allow_entry_active_uniq (active_key),
    INDEX nowo_ai_guard_allow_entry_expires_idx (expires_at),
    INDEX nowo_ai_guard_allow_entry_tenant_idx (tenant_ref),
    INDEX nowo_ai_guard_allow_entry_created_idx (created_at, id),
    PRIMARY KEY (id)
);
```

Then schedule the compile every minute on every node (each node keeps its own snapshot file, default
`var/ai_guard/allowlist.json`; changes made on a node are compiled there at once):

```bash
* * * * * php bin/console nowo:ai-guard:allowlist:compile
```

The snapshot file is written with mode 0640 whatever the umask: run the compile as a user in the web server's group
(or as the web server's user), so the workers can read it.

`allowlist.prefix_key_secret` keys the prefix entries (default `%kernel.secret%`, at least 32 bytes). Set it from the
environment and never change it: a new secret makes existing prefix entries match nothing.

### Runtime settings and audit trail

`nowo-tech/runtime-setting-contract` is now required. Nothing changes until a setting reads the database:

```yaml
nowo_ai_guard:
    runtime:
        mode: { source: db_then_env }
        zone_modes: { source: db_then_env }
```

A database source needs the contract's Symfony bundle
(`Nowo\RuntimeSettingContract\Bridge\Symfony\NowoRuntimeSettingBundle`) with a `source` and, to change values from
the pages, a `writer` service. Without a writer the settings and zone mode pages are read-only. Policy changes are written to
the `ai_guard` log channel at `notice` (`audit.log_level`); with the audit bundle's action log recorder registered
they go there instead (`audit.auditkit: true` by default).

### Challenge action

Nothing changes until a zone opts in. To challenge clients in a zone:

```bash
composer require nowo-tech/altcha-type-bundle symfony/rate-limiter
```

```yaml
# config/bundles.php: Nowo\AltchaTypeBundle\NowoAltchaTypeBundle::class => ['all' => true]
# config/routes/nowo_altcha_type.yaml: the proof-of-work bundle's challenge route
nowo_altcha_type:
    resource: '@NowoAltchaTypeBundle/Controller/'
    type: attribute
```

```yaml
nowo_ai_guard:
    challenge:
        secret: '%env(AI_GUARD_CHALLENGE_SECRET)%'   # at least 32 random bytes
    zones:
        docs:
            challenge: { enabled: true }              # evidence-only blocks become challenges here
            rules:
                - { when: { class: declared_bot }, action: challenge }
```

The verify route comes from the bundle's route loader (`type: nowo_ai_guard`, import it without a prefix; it is
registered even with `ui.enabled: false`). If a firewall locks every path, allow `^/_ai-guard/challenge` and
`^/_nowo/altcha/challenge` anonymously. The pass cookie is `Secure`: serve the site over HTTPS (browsers accept it on
`localhost`).

### Appeals

Off by default. Appeals need the database allow entries (`allowlist.database: true`, see above), TwigBundle,
`symfony/form`, `symfony/rate-limiter` and the challenge provider (the proof-of-work form bundle, set up as in
[Challenge action](#challenge-action), or your `challenge.provider`); no zone has to opt in to challenges.

```yaml
nowo_ai_guard:
    appeals:
        enabled: true
        # collect_contact: false     # Q-AG2-6: the reference is enough
        # rate_limit: { per_prefix: 3, per_reference: 3, global: 100, cache_pool: cache.app }
```

The challenge and appeal counters live in `challenge.rate_limit.cache_pool` and `appeals.rate_limit.cache_pool`
(`cache.app` by default). Give them a dedicated pool that drops expired items, shared by every node: Redis (keys
expire with their TTL) or, on a single node, APCu. A filesystem pool keeps expired items until a prune, so a flood
from many networks grows the disk of a pool the application also uses (schedule `cache:pool:prune` if you keep one).

```yaml
framework:
    cache:
        pools:
            cache.ai_guard_rate_limiter:
                adapter: cache.adapter.redis   # or cache.adapter.apcu on a single node
                default_lifetime: 3600
nowo_ai_guard:
    challenge:
        rate_limit: { cache_pool: cache.ai_guard_rate_limiter }   # global_per_minute: 600 caps the whole site
    appeals:
        rate_limit: { cache_pool: cache.ai_guard_rate_limiter }
```

The table `nowo_ai_guard_appeal`; on MySQL the migration amounts to (binary collations on the exact-match columns):

```sql
CREATE TABLE nowo_ai_guard_appeal (
    id VARCHAR(36) NOT NULL,
    reference CHAR(10) NOT NULL,
    decision_id VARCHAR(36) DEFAULT NULL,
    status VARCHAR(16) NOT NULL,
    zone VARCHAR(64) DEFAULT NULL,
    tenant_ref VARCHAR(128) DEFAULT NULL,
    verdict_class VARCHAR(32) DEFAULT NULL,
    operator_id VARCHAR(64) DEFAULT NULL,
    reason_code VARCHAR(32) DEFAULT NULL,
    rule_ref VARCHAR(64) DEFAULT NULL,
    action VARCHAR(16) DEFAULT NULL,
    ip_prefix_hash VARCHAR(32) NOT NULL,
    key_epoch VARCHAR(6) NOT NULL,
    allow_key CHAR(64) NOT NULL,
    message LONGTEXT NOT NULL,
    contact_email VARCHAR(254) DEFAULT NULL,
    contact_hash CHAR(64) DEFAULT NULL,
    submissions INT NOT NULL,
    created_at DATETIME NOT NULL,
    resolved_at DATETIME DEFAULT NULL,
    resolved_by VARCHAR(128) DEFAULT NULL,
    resolution_note VARCHAR(500) DEFAULT NULL,
    allow_entry_id VARCHAR(36) DEFAULT NULL,
    version INT NOT NULL,
    open_key CHAR(10) DEFAULT NULL,
    UNIQUE INDEX nowo_ai_guard_appeal_open_uniq (open_key),
    INDEX nowo_ai_guard_appeal_status_idx (status, created_at),
    INDEX nowo_ai_guard_appeal_created_idx (created_at, id),
    INDEX nowo_ai_guard_appeal_reference_idx (reference, allow_key),
    INDEX nowo_ai_guard_appeal_contact_idx (contact_hash),
    INDEX nowo_ai_guard_appeal_tenant_idx (tenant_ref),
    INDEX nowo_ai_guard_appeal_resolved_idx (resolved_at),
    PRIMARY KEY (id)
);
```

The form lives under `appeals.path` (default `/_ai-guard/appeal`) and comes from the bundle's route loader (also with
`ui.enabled: false`). If a firewall locks every path, allow `^/_ai-guard/appeal/` and `^/_nowo/altcha/challenge`
anonymously. In production the rate limits need a cache pool shared by every node. The links, form tokens, contact
hashes and counters are keyed with `allowlist.prefix_key_secret`: changing it invalidates links already shown.

### Breaking changes in 0.2.0

None for configuration and the request path. The new ports (`DecisionReaderInterface`,
`DecisionReferenceBackfillInterface`, `AiGuardAccessCheckerInterface`, `ActorResolverInterface`,
`AllowEntriesStoreInterface`, `AllowSnapshotProviderInterface`, `AllowSnapshotWriterInterface`,
`AiGuardSettingsWriterInterface`, `AiGuardAuditSinkInterface`) are additive; `DecisionStoreInterface` is unchanged.
To note:

- `AiGuardAction` gains `zones.view`, `allowlist.view`, `settings.view` (access) and `allow_entry.create`,
  `allow_entry.revoke`, `zone_mode.change`, `setting.change` (manage): a host access checker with an exhaustive
  `match` must handle them.
- `nowo:ai-guard:purge` also reports the deleted allow entries and appeals; `Purger::purge()` returns
  `allow_entries`, `appeals` and `appeals_expired` counts.
- `AiGuardAction` also gains `appeals.view`, `appeal.view` (access) and `appeal.decide` (manage).
- `AiGuardSettings` gains the trailing constructor arguments `appealsCollectContact`, `appealsAllowDays` and
  `appealsRetentionDays`; `BlockedResponseFactory` and `ChallengeResponseFactory` an optional trailing
  `AppealLinker`.
- `Action::SUPPORTED` now contains `challenge`; the 0.1 list is `Action::BASIC` (still the default of
  `tenant_overridable`). A `challenge` in a zone that did not opt in now fails with "needs challenge.enabled: true"
  instead of "available from AiGuardBundle 0.2".
- `ReasonCode` gains `challenge_passed`, `challenge_fallback`, `verified_no_challenge` and `challenge_refused`; a
  host `match` on it must handle them.
- `Zone` gains the trailing constructor arguments `challenge` and `evidenceAction`, `AiGuardSettings` the trailing
  `challengePassTtl`, and `GuardRequest::guard()` the optional `$pass` and `$prefersHtml` (all with defaults).

## To 0.1.0

### First release

Nothing to upgrade from. Follow [INSTALLATION.md](INSTALLATION.md).

### Tables

`nowo_ai_guard_decision`, `nowo_ai_guard_daily_stat`, `nowo_ai_guard_catalog_state` (prefix configurable). Create
them with your migrations.

### Configuration

Every key is optional. Without zones the bundle classifies nothing; zones observe until set to `enforce`.

### Breaking changes

None (first release). In 0.x a minor release may change configuration or ports; each change is listed here.
