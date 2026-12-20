# AI Guard Bundle demo (Symfony 8.1, FrankenPHP worker, MySQL 8.4)

```bash
make up      # http://localhost:8291 (127.0.0.1 only)
make setup   # composer install + database schema
make ranges  # (re)import the demo GPTBot ranges
make down
```

## What it shows

One guard, four zones (`config/packages/nowo_ai_guard.yaml`, global mode `enforce`, `/health` exempt):

| Zone | Matches | Mode | Policy |
|---|---|---|---|
| `docs` | `^/docs(/|$)` | enforce | block a spoofed bot, block purpose `training`, block `suspected_automation` at band `high` (HTML 403 with a reference) |
| `api` | `^/api/` | enforce | block a spoofed bot, answered as `application/problem+json` (`AIG_001`) |
| `app` | route `app_*` | observe | rule `purpose: training -> block` with `dry_run`: logged as "would block", never refused |
| `members` | `^/members(/|$)` | enforce | challenge (0.2): a proof of work in the browser (AltchaTypeBundle), then a pass cookie for 30 minutes; spoofed bots blocked |
| `default` | everything else | observe | classified and logged only |

Appeals (0.2) are on: every 403 and challenge page links to `/_ai-guard/appeal/{reference}`, where the visitor solves
the proof of work and sends a short message (no contact field by default). The status page shows whether the appeal is
open, approved or rejected. The admin pages that review appeals are not enabled in this demo.

Pages: `/` (zones and the verdict of the current request), `/docs/{page}` (`docs_show`), `/app/dashboard`
(`app_dashboard`), `/members` (`members`, behind the challenge; the pass cookie is `Secure`, which browsers accept on
`localhost` / `127.0.0.1`), `/api/ping` (`api_ping`, `{"ok":true}`), `/decisions` (latest 50 rows of
`nowo_ai_guard_decision` and the `nowo_ai_guard_daily_stat` totals, plain DBAL), `/health` (`ok`). Pages read the verdict from the
request attribute `_nowo_ai_guard_verdict` (class, operator, purpose, band, evidence).

## Spoofed versus verified

`catalog.outbound.enabled` is `false` (air-gapped demo): the entrypoint imports
`config/ai_guard/gptbot-ranges.json` for the GPTBot source (`nowo:ai-guard:catalog:import https://openai.com/gptbot.json ...`).
The file holds two documentation networks (192.0.2.0/24, 198.51.100.0/24) that no real client uses, so **any GPTBot
claim you send is a spoofed bot**. To see a verified GPTBot instead, put the network of your client in that file and
run `make ranges`.

```bash
curl -i -A 'GPTBot/1.3' http://localhost:8291/docs/intro          # 403, HTML with the reference
curl -i -A 'GPTBot/1.3' http://localhost:8291/api/ping            # 403, application/problem+json, AIG_001
curl -i -A 'GPTBot/1.3' http://localhost:8291/app/dashboard       # 200 (observe); /decisions then lists would_action=block
curl -i http://localhost:8291/docs/intro                          # 200
```

Decisions are written after the response (`kernel.terminate`), so reload `/decisions` once if a row is missing. Allow
decisions are not stored as rows (`decisions.sample_rate` 0); they only increment the daily totals.

The IP hash, challenge and prefix key secrets are the placeholders `AI_GUARD_IP_SECRET`, `AI_GUARD_CHALLENGE_SECRET`
and `AI_GUARD_PREFIX_KEY_SECRET` of `.env.example`; use real random values anywhere else.

## Checks

```bash
make test      # lint:container, lint:twig
make verify    # HTTP 200 on /
make test-e2e  # Playwright (official image), after make up; 12 tests
```
