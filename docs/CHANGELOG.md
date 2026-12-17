# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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
