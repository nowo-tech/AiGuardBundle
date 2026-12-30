# Usage

## Table of contents

- [How a request is handled](#how-a-request-is-handled)
- [Reading the verdict](#reading-the-verdict)
- [Zones on controllers](#zones-on-controllers)
- [Standard host](#standard-host)
- [DDD / hexagonal host](#ddd--hexagonal-host)
- [Tenants](#tenants)
- [Runtime settings from a database](#runtime-settings-from-a-database)
- [Evidence detectors](#evidence-detectors)
- [Events](#events)
- [Decisions through Messenger](#decisions-through-messenger)
- [Blocked page](#blocked-page)
- [Challenge page](#challenge-page)
- [Appeal form](#appeal-form)
- [Console](#console)
- [Reading the stored data](#reading-the-stored-data)
- [Admin pages](#admin-pages)
- [Simulator](#simulator)
- [Allow entries](#allow-entries)
- [Audit trail](#audit-trail)
- [Personal data requests](#personal-data-requests)

## How a request is handled

1. `kernel.request` (priority 16, after routing): main requests only; exempt paths, `/_wdt` and `/_profiler` skipped.
2. The zone is resolved (controller attribute, then matchers, then `default`). When the global or the zone mode is
   `off`, nothing more happens: no classification, no record.
3. The tenant is resolved through `tenant_resolver` (none by default) and its override read through
   `tenant_policy_provider`.
4. The request is classified against the in-memory catalog snapshot (see [DETECTION.md](DETECTION.md)).
5. The policy decides `allow`, `log`, `challenge` or `block` and the would-be action; a challenge with a valid pass
   for the zone becomes `allow`.
6. A blocked request gets the 403 response at once, a challenged one the interstitial; every request keeps the
   verdict and decision in its attributes.
7. `kernel.terminate`: the decision record is written (or dispatched to Messenger) and removed from the request.

The guard never throws into the request: a failure allows the request and logs an error, except in an enforcing zone
with `fail_closed: true`, which blocks with `AIG_002`.

## Reading the verdict

```php
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;

$verdict  = $request->attributes->get(AiGuardListener::VERDICT_ATTRIBUTE);  // ?Verdict
$decision = $request->attributes->get(AiGuardListener::DECISION_ATTRIBUTE); // ?Decision

if ($verdict instanceof Verdict && $verdict->class->value === 'verified_bot') {
    // $verdict->operatorId, $verdict->entryId, $verdict->purpose, $verdict->confidence->band, $verdict->evidence
}
```

Requests outside every zone (and no `default` zone) carry no verdict.

## Zones on controllers

```php
use Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute\AiGuardZone;

#[AiGuardZone('docs')]
final class DocsController
{
    public function page(): Response { /* zone docs */ }

    #[AiGuardZone('api')]
    public function export(): Response { /* zone api */ }
}
```

The attribute is read at container build from services tagged `controller.service_arguments`; no reflection happens
at request time. The zone must be declared in `nowo_ai_guard.zones`.

## Standard host

Configuration only: declare zones and rules in `config/packages/nowo_ai_guard.yaml`, schedule the commands, read the
verdict where useful. The default entity manager holds the tables.

## DDD / hexagonal host

- Point `doctrine.entity_manager` to the manager of your infrastructure connection; keep `mapping: xml` so no
  attribute of the bundle is scanned.
- Implement the ports in your infrastructure layer and pass their service ids: `config_provider`,
  `tenant_resolver`, `tenant_policy_provider`. They receive and return the bundle's domain value objects
  (`RequestFacts`, `TenantRef`, `ZoneId`, `TenantPolicyOverride`, `AiGuardSettings`) with no Symfony or Doctrine type.
- Listen to the domain events (`Nowo\AiGuardBundle\Domain\Event\*`) to feed your audit log or metrics.
- `decisions.store: none` keeps the bundle out of your database entirely.

## Tenants

```php
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\TenantPolicyOverride;
use Nowo\AiGuardBundle\Domain\Port\TenantPolicyProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantResolverInterface;

final class OrganisationAiPolicy implements TenantResolverInterface, TenantPolicyProviderInterface
{
    public function resolve(RequestFacts $facts): ?TenantRef
    {
        // From the host name or the route; never a database query per request: cache what you need.
        return $this->organisations->refForHost($facts->host);
    }

    public function forTenant(TenantRef $tenant, ZoneId $zone): ?TenantPolicyOverride
    {
        $preference = $this->preferences->aiCrawlers($tenant->value, $zone->value); // cached
        if ($preference === null) {
            return null; // instance policy
        }

        return new TenantPolicyOverride(Mode::tryFrom($preference->mode), $preference->rules);
    }
}
```

```yaml
nowo_ai_guard:
    tenant_resolver: App\Ai\OrganisationAiPolicy
    tenant_policy_provider: App\Ai\OrganisationAiPolicy
```

Bounds: a tenant can only lower the zone mode (`enforce` → `observe` → `off`); its rules run before the zone rules,
may only choose actions in the zone's `tenant_overridable`, and never apply to a spoofed crawler. The tenant reference
is stored with decisions and aggregates. Both ports run on the hot path: answer from memory.

## Runtime settings from a database

Implement `AiGuardConfigProviderInterface::settings(): AiGuardSettings` with a version-checked cache (for example a
cache item invalidated when the settings row changes) and set `config_provider`. `AiGuardSettings::DECLARED` lists the
keys, types and defaults for a settings screen.

Or let the bundle do it through `nowo-tech/runtime-setting-contract`: set `runtime.<setting>.source: db_then_env` and
register the contract's `NowoRuntimeSettingBundle` with a source and a writer; the settings and zone pages then change the values (see
[CONFIGURATION.md](CONFIGURATION.md#runtime-settings-req-runtime-004)).

## Evidence detectors

```php
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Signal;
use Nowo\AiGuardBundle\Domain\Model\SignalKind;
use Nowo\AiGuardBundle\Domain\Port\DetectorInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute\AsAiGuardDetector;

#[AsAiGuardDetector(priority: 10)]
final class HeadlessBrowserDetector implements DetectorInterface
{
    public function detect(RequestFacts $facts): array
    {
        return str_contains($facts->userAgent, 'HeadlessChrome')
            ? [new Signal('host_headless', SignalKind::Evidence, 'HEADLESS_UA', null, 2.5, 'browser_automation')]
            : [];
    }
}
```

Detectors are autoconfigured (`nowo_ai_guard.detector` tag). They must be stateless and fast: no I/O. Weights range
-3..3; signals sharing a group count once (the strongest). Evidence alone never blocks (`allow_evidence_block`
arrives with the identity stage, 0.4). `RequestFacts::header()` exposes an allowlist of request headers (never cookies or
authorization).

## Events

| Event | When | Payload |
| --- | --- | --- |
| `AiTrafficClassified` | every non-`unknown` verdict, and `event_sample_rate` of the unknown ones | decision id, zone, class, entry, operator, purpose, band, action, catalog version |
| `AiPolicyEnforced` | the action or the would-be action interrupts (`block`) | decision id, zone, mode, action, would-be action, reason code, rule reference |
| `AiCatalogUpdated` | after a sync or import that accepted ranges | catalog version, updated and failed sources |
| `AiCatalogSyncFailed` | per failed source | source URL, error code |
| `AiChallengeIssued` | the interstitial is shown | decision id, zone, class, reason code, rule reference |
| `AiChallengePassed` | a solved challenge issued a pass | zone, expiry |
| `AiAppealSubmitted` | an appeal was received (new or merged) | appeal id, reference, zone, merged |
| `AiAppealResolved` | an appeal was approved or rejected | appeal id, status, zone, allow entry id |
| `AiPolicyChanged` | after an allow entry, zone mode or setting change was saved | action, subject, actor, tenant, before / after codes |

Events carry ids and codes only: no address, no User-Agent. `nowo:ai-guard:classify` dispatches none.

## Decisions through Messenger

```yaml
nowo_ai_guard:
    decisions: { transport: messenger }
framework:
    messenger:
        routing:
            Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecision: async
```

The message is dispatched on `kernel.terminate` of its own request, and handled by
`RecordAiGuardDecisionHandler`, which its `#[AsMessageHandler]` attribute registers: you declare nothing. Without this
option (`transport: terminate`, the default) no message exists and the decision is written after the response.

Give the transport a retry strategy and a failure transport, so a short database outage loses no decision. Both
transports must live **outside the database that can fail** (the one with the tables of the bundle): a broker, or a
Doctrine transport on a connection to another server, as `queue` here. The retries of this sample cover about an hour
(10 s, 40 s, 160 s, 11 min, 43 min):

```yaml
framework:
    messenger:
        failure_transport: failed
        transports:
            async:
                dsn: '%env(MESSENGER_TRANSPORT_DSN)%'    # a broker
                retry_strategy: { max_retries: 5, delay: 10000, multiplier: 4 }
            failed: 'doctrine://queue?queue_name=failed'    # another server than the tables of the bundle
        routing:
            Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecision: async
```

```bash
php bin/console messenger:consume async
php bin/console messenger:failed:show
php bin/console messenger:failed:retry
```

- **A failed write** is thrown again by the handler. The transport retries the message, and after `max_retries` moves it
  to the failure transport. Without a failure transport, Messenger drops it: the decision is missing from the pages,
  and the visitor's request is not affected.
- **A transport that is down** when the request ends cannot take the message: the bundle logs the error, and that
  decision is lost. The visitor's request is not affected either. The same goes for a transport in the database that
  fails: neither the message nor the failed one can be stored.
- **A malformed message** (edited, or from an incompatible version) fails at every retry and ends in the failure
  transport too. Remove it with `messenger:failed:remove`.
- **A redelivery** never duplicates a stored row (idempotent insert by id); see
  [CONCURRENCY.md](CONCURRENCY.md#messenger-redelivery) for the aggregate.
- The message holds scalars only: the keyed hash of the network, never the address.

## Blocked page

403, `Cache-Control: no-store, private`. HTML from `@NowoAiGuardBundle/blocked.html.twig` (override it in
`templates/bundles/NowoAiGuardBundle/blocked.html.twig`; variables `code` and `reference`; every template and the rules:
[TEMPLATES.md](TEMPLATES.md#overrides)), translated in 10
locales (domain `NowoAiGuardBundle`; [your own texts](CONFIGURATION.md#translations)). Without Twig a minimal page is served. JSON zones (or clients preferring JSON
with `response: auto`) get `application/problem+json` with `code` `AIG_001` (policy) or `AIG_002` (fail-closed) and
the `reference` of the decision, which support staff can find in `nowo_ai_guard_decision`.

## Challenge page

`@NowoAiGuardBundle/challenge.html.twig` (override it like the blocked page; variables `form`, `widget`, `error`,
`code`, `reference`), status `zones.<id>.challenge.status` (403 by default), `no-store, private`. The form posts to
`challenge.path` with the zone, the return path and the solution; the widget is the proof-of-work bundle's
(`<altcha-widget>` with its script; the CSP nonce of the `csp_nonce` request attribute is added). After a solved
challenge the visitor gets the pass cookie and a 303 back to the page; a failed one shows the page again with an
error. Without Twig or forms a minimal page is served.

A host provider (`challenge.provider: <service id>`) implements `ChallengeProviderInterface`: `render()` returns the
widget markup with a hidden input named `ChallengeContext::$field`, `verify()` checks the posted solution and must
refuse a reused one.

## Appeal form

With `appeals.enabled` both pages show the link `appeal_url` (null otherwise). `@NowoAiGuardBundle/appeal.html.twig`
(override it like the blocked page) has one template for every state: `form` (the message, the contact field only with
`appeals.collect_contact`, the hidden link and form tokens and the proof-of-work widget), `thanks` (with the status
link), `status` (the appeal sent from the visitor's network, its state and the answer), `invalid_link` (410),
`too_many` (429 with `Retry-After`) and `full` (503). Every answer is `no-store`, `noindex` and `no-referrer`, and the
same for every reference. A visitor's message and an admin's answer are plain text, printed escaped.

Admins find the appeals under the Appeals tab of the pages: the queue (state, zone, tenant and reference filters),
the appeal page and the approve / reject dialog. Approving can create an allow entry for the appellant's network in a
zone, for `appeals.allow_days`.

## Console

```bash
php bin/console nowo:ai-guard:catalog:sync [--source=URL] [--dry-run] [--no-rdns]
php bin/console nowo:ai-guard:rdns:verify              # 0.2.1, with rdns.enabled: every few minutes
php bin/console nowo:ai-guard:catalog:import URL FILE [--dry-run] [--accept-change]
php bin/console nowo:ai-guard:catalog:status
php bin/console nowo:ai-guard:classify --ua='...' [--ip=...] [--path=/] [--host=...] [--method=GET] [--route=...]
php bin/console nowo:ai-guard:purge
php bin/console nowo:ai-guard:decisions:backfill-reference [--chunk=1000]
php bin/console nowo:ai-guard:allowlist:compile        # every minute on every node
php bin/console nowo:ai-guard:allowlist:list [--status=active|expired|revoked|all] [--kind=prefix|operator|cidr]
php bin/console nowo:ai-guard:allowlist:add KIND VALUE --reason='...' [--days=30] [--zone=ID] [--tenant=REF]
php bin/console nowo:ai-guard:allowlist:revoke ID
php bin/console nowo:ai-guard:personal-data count|export|erase --contact=EMAIL | --tenant=REF
```

`classify` shows the zone, verdict, evidence and decision a request would get, without recording it. With
`rdns.enabled`, `catalog:sync` also runs the reverse-DNS check after the feeds (not with `--source`, `--dry-run` or
`--no-rdns`); `rdns:verify` runs only the check. Both print the checked, verified, rejected, skipped and expired
counts, the DNS queries sent, and whether a budget stopped the run; while another run holds the lock they skip and say so
(`rdns:verify` exits 75).

## Reading the stored data

`nowo_ai_guard_daily_stat` answers "how much AI traffic, from whom, for what, and what did we do" per day and zone;
`nowo_ai_guard_decision` holds the recent notable decisions with their reason code, rule reference and reference id.
`DecisionReaderInterface` (`DbalDecisionReader`) reads them: a keyset page of decision rows, one row by id, the
aggregates of a day range summed per key. The admin pages use it.

## Admin pages

With `ui.enabled: true` (see [CONFIGURATION.md](CONFIGURATION.md#admin-pages)):

| Page | Path | Shows |
| --- | --- | --- |
| Overview | `{prefix}/` | last 7 and 30 UTC days from the aggregates: hits, blocks, what observe zones and dry-run rules would block or challenge, spoofed claims, catalog health, per zone × class × action, top operators |
| Decisions | `{prefix}/decisions` | stored decisions, newest first, 25 a page (`ui.per_page`), filters zone, class, operator, action, would-action, tenant, from / to (UTC days); `q` searches by reference |
| Decision | `{prefix}/decisions/{id}` | codes, rule reference, evidence, catalog version, the first 8 hex characters of the prefix hash, the User-Agent excerpt for bot classes only |
| Catalog | `{prefix}/catalog` | per ranges source: entries, accepted ranges and their age, networks, last sync and error, state |

A visitor quotes the 10-character reference of the 403 page; type it in the search box in any case (`I` and `L` are
read as `1`, `O` as `0`). The pages render the UiKit scaffolds (themed once for every house bundle), answer
`Cache-Control: no-store` and `X-Robots-Tag: noindex`. Templates, blocks and overrides: [TEMPLATES.md](TEMPLATES.md).

| Page | Path | Shows / changes |
| --- | --- | --- |
| Zones | `{prefix}/zones` | each zone's configured and effective mode, its matcher and rules |
| Zone | `{prefix}/zones/{id}` | the zone; `…/mode` switches its mode after a 7-day preview of what the new mode would have done (from the aggregates) |
| Settings | `{prefix}/settings` | every runtime setting, its value and source; `…/settings/{key}` changes one |
| Allowlist | `{prefix}/allowlist` | allow entries (filters status, kind, zone, tenant; keyset pager); `…/new` and `…/{id}/revoke` |

Change forms need `security.manage_roles`, open in a dialog and refuse a value that changed since they were shown.
Without a runtime settings writer the zone mode and settings forms are replaced by a read-only notice.

## Simulator

With `ui.enabled` and `ui.simulator: true` (0.2.1), `{prefix}/simulator` asks for a User-Agent, a client address, a
method, a host (empty: the current one), a path (the query string is ignored), an optional route name and optional
headers (one `Name: value` per line, at most 10, only the headers the classifier reads: `accept`, `accept-language`,
`accept-encoding`, `sec-fetch-mode`, `sec-fetch-site`, `sec-fetch-dest`, `sec-ch-ua`, `signature-agent`,
`signature-input`, `from`). It shows the zone and mode, the class, entry, operator, purpose, confidence, evidence,
action, would-be action, reason, rule and catalog version, or that the request would not be classified (global mode or
zone off, exempt path). It runs the request-path use case in simulate mode, the same as `nowo:ai-guard:classify`:
nothing is stored or counted, no event is dispatched and no reverse-DNS candidate is written. The page needs
`security.manage_roles` and a CSRF token, and prints every value escaped.

## Allow entries

With `allowlist.database: true`, create an entry from the allowlist page or the console. A prefix entry takes an
address and allows its /24 (IPv4) or /48 (IPv6); only a keyed hash of the network is stored, so the list shows the
first 8 hex characters of it. An operator entry allows the verified claims of a catalog operator; a spoofed claim is
never allowed. A CIDR entry allows a network no wider than /8 or /16. Every entry expires (1 to `allowlist.max_days`
days) and can be revoked; expired and revoked entries are purged after `retention.allow_entries_days`.

Each node answers from its snapshot file. A change made on a node is compiled there at once; the other nodes pick it
up at their next `nowo:ai-guard:allowlist:compile` run, so schedule it every minute on every node.

## Audit trail

Every saved change (allow entry created or revoked, zone mode or setting changed) dispatches `AiPolicyChanged` and is
written to the audit sink with its actor (the signed-in user, or `cli:<user>` from the console), the subject and the
before / after codes, never an address:

- default: the `ai_guard` log channel at `audit.log_level` (`notice`);
- the audit bundle's action log when its `ActionLogRecorderInterface` is registered (`audit.auditkit: true`);
- your own `AiGuardAuditSinkInterface` service with `audit.sink`.

A failing sink is logged and never undoes the change.

## Personal data requests

`AiGuardPersonalDataInterface` (registered with `appeals.enabled`) answers a data subject request: `count()`,
`export()` (the appeals with their message, contact and answer) and `erase()`, for a `PersonalDataSubject::contact()`
(the e-mail an appellant gave; its keyed hash finds the rows) or a `PersonalDataSubject::tenant()` (its appeals,
allow entries, decisions and daily aggregates). `nowo:ai-guard:personal-data` runs the same from the console (export
prints JSON). After a tenant erasure, run `nowo:ai-guard:allowlist:compile` on every node (or wait for the scheduled
compile) so the erased allow entries leave the snapshots.
