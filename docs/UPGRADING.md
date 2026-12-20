# Upgrading

## Table of contents

- [To 0.2.0](#to-020)
  - [Decision reference column](#decision-reference-column)
  - [Admin pages](#admin-pages)
  - [Breaking changes in 0.2.0](#breaking-changes-in-020)
- [To 0.1.0](#to-010)
  - [First release](#first-release)
  - [Tables](#tables)
  - [Configuration](#configuration)
  - [Breaking changes](#breaking-changes)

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

### Breaking changes in 0.2.0

None. The new ports (`DecisionReaderInterface`, `DecisionReferenceBackfillInterface`, `AiGuardAccessCheckerInterface`,
`ActorResolverInterface`) are additive; `DecisionStoreInterface` is unchanged.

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
