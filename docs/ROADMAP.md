# Roadmap

## Table of contents

- [Slices](#slices)
- [0.1.0: observe and enforce at the edge](#010-observe-and-enforce-at-the-edge)
- [0.2.0: admin UI, challenge and appeals](#020-admin-ui-challenge-and-appeals)
- [0.3.0: agents](#030-agents)
- [0.4.0 and later](#040-and-later)
- [Road to 1.0.0](#road-to-100)

## Slices

Each release is a usable slice; the 0.1 model already has the slots the later ones fill (see
[ARCHITECTURE.md](ARCHITECTURE.md#planned-slots)).

## 0.1.0: observe and enforce at the edge

AI crawlers from the catalog; zones, rules, allowlist; actions allow / log / block; observe by default; verdicts with
evidence scoring; daily range sync through OutboundUrlGuard and manual import; decision rows and daily aggregates;
events; tenant and settings ports; console.

## 0.2.0: admin UI, challenge and appeals

- Admin pages (UiKit / FormKit, house access pattern): traffic overview from the aggregates, decision search by
  reference, catalog status, zone modes and runtime settings.
- `challenge` action (proof of work / interstitial), opt-in per zone; in a zone that opted in it is the default for
  evidence-only verdicts instead of `log` (built: 0.2 S3).
- Appeals: a form on the 403 and challenge pages carrying the decision reference, reviewed by instance admins;
  an approval can add an allow entry (built: 0.2 S4).
- Reverse-DNS verification for operators that publish no ranges (in the sync, never on the request path) (built:
  0.2.1).
- More range feed formats: `sail_toml` and `cidr_text` (built: 0.2.1).
- A simulator page: what a request would be classified and decided as, without side effects (built: 0.2.1).
- Audit trail of policy changes when policy can be managed at runtime.

## 0.3.0: agents

- Browser agents and signed agents (`verified_agent`, HTTP message signatures).
- `throttle` and `flag` actions.
- An API and MCP operations for the decisions and the policy.
- Tenant-scoped admins. Prerequisite: the decision, appeal and allowlist list pages (and any list in the API) must
  first filter their rows by the tenants the actor may see. In 0.2 they are checked with the filter's tenant only,
  which is right for instance admins (Q-AG2-9); the per-record checks already use the record's tenant.

## 0.4.0 and later

- A second classification stage on response text (`Stage`), opt-in.
- Allowlist by user role.
- Shared ranges store for multi-node setups.

## Road to 1.0.0

Stable configuration and ports, one minor without breaking changes, the security audit of every slice, and the
catalog package at 1.0.
