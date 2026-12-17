# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- First release slice (0.1.0, not tagged yet).
- Request classification for the zones the host declares (paths, route globs, hosts, `#[AiGuardZone]`): verdicts
  `verified_bot`, `spoofed_bot`, `declared_bot`, `attributed_agent`, `suspected_automation`, `unknown`, from the
  `nowo-tech/ai-crawler-catalog` data, the accepted vendor ranges and evidence scoring.
- Policy per zone: ordered rules, allowlist (search engines by default; never for spoofs), modes off / observe /
  enforce (observe by default), dry-run rules, evidence and authenticated downgrades, actions allow / log / block.
- 403 responses: overridable Twig page in 10 locales, `application/problem+json` with `AIG_001` / `AIG_002`.
- Range sync through OutboundUrlGuard (`nowo:ai-guard:catalog:sync`), manual import for air-gapped hosts, parser and
  plausibility gate, ranges file per node picked up by workers without restart, `catalog:status`.
- Decision rows and daily aggregates through DBAL write units (idempotent rows, atomic counters), Messenger
  transport, `nowo:ai-guard:purge`, privacy-preserving prefix hashes with a monthly key.
- Events `AiTrafficClassified`, `AiPolicyEnforced`, `AiCatalogUpdated`, `AiCatalogSyncFailed`; evidence detectors
  (`#[AsAiGuardDetector]`); ports for runtime settings, tenants and per-tenant policy.
- `nowo:ai-guard:classify` to simulate a request.
- Demos for Symfony 8.1 and 7.4 on FrankenPHP worker mode with Playwright tests.
