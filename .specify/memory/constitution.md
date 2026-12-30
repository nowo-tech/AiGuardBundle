# AiGuardBundle Constitution

## Core Principles

### I. Documented integrator contract
Product behaviour lives in the accepted design contract (v0.1, owner answers Q-AG-1 … 17 and the host application answers QB-AG of
2026-12-17), `specs/001-baseline/spec.md`, `docs/SPEC-DRIVEN-DEVELOPMENT.md` and the integrator docs (`USAGE.md`,
`CONFIGURATION.md`, `DETECTION.md`, `PRIVACY.md`). The code is the reference for 0.1.0; demos are illustrative unless
promoted in the spec.

### II. Spec-first, test-proven
PHPUnit, PHPStan (level max, FrankenPHP rulesets) and Deptrac are the mechanical proof. Behavioural changes require
tests; the coverage of `src/` stays at 100 %.

### III. 100% code inventory traceability
Every production file under `src/` appears in `specs/001-baseline/code-inventory.md` with a semantic requirement id.
New, moved or removed files update the inventory in the same pull request.

### IV. Cursor + Spec Kit
GitHub Spec Kit is initialized with **Cursor Agent** (`cursor-agent`, scripts `sh`). Skills live in
`.cursor/skills/speckit-*`.

### V. Symfony compatibility
Follow the PHP (`>=8.2 <8.6`) and Symfony (`^7.4 || ^8.0`) ranges of `composer.json` and the README badges.

### VI. Standard by default, DDD opt-in
Works out of the box in a standard Symfony project (YAML zones, `#[AiGuardZone]`, default adapters); usable from a
strict DDD / hexagonal host (ports for settings, tenants and tenant policy, XML mapping, separate entity manager,
`store: none`). Public contracts are interfaces and value objects without Symfony, Doctrine or HTTP types; layers are
checked by Deptrac. Both host kinds are tested.

### VII. Cheap, safe edge
The request path never queries a database, calls the network or takes a lock. Evidence alone never blocks by default;
spoofed crawlers are never allowlisted; observe is the default mode; the guard fails open unless a zone opts into
fail closed. Writes happen after the response in idempotent write units. No client address is stored (monthly-keyed
prefix hash); messages and logs never carry request values.

### VIII. Worker-safe
FrankenPHP worker mode with the kernel kept alive and not reset: no request, client or tenant state in services; the
one cache (the compiled catalog snapshot) is version-checked by file stamp; a 5 000-request worker test with two
tenants and a ranges swap proves flat memory and no leak between requests.

## Governance
Amendments update this file, the baseline spec when principles affect behavior, and `docs/CHANGELOG.md` when
consumer-visible.

**Version**: 1.0.0 | **Ratified**: 2026-12-17 | **Last Amended**: 2026-12-17
