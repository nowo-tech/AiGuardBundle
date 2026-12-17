# Upgrading

## Table of contents

- [To 0.1.0](#to-010)
  - [First release](#first-release)
  - [Tables](#tables)
  - [Configuration](#configuration)
  - [Breaking changes](#breaking-changes)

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
