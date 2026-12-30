# Templates

The Twig templates of the bundle (REQ-UI-003, REQ-TWIG-001): what each one shows, and how a host application changes
them. The admin pages extend a UiKit scaffold and fill its data blocks only; the controllers build the view models
with `AdminPages`, `PolicyPages` and `AppealPages` (`Nowo\AiGuardBundle\Infrastructure\Symfony\View`). Contract test:
`tests/Integration/Admin/PageContractTest.php` (UiKit `PageContractTestCase`, strict missing-message rule).

## Table of contents

- [Admin pages](#admin-pages)
- [Unique pages](#unique-pages)
- [Dialog fragments and partials](#dialog-fragments-and-partials)
- [Public pages](#public-pages)
- [Overrides](#overrides)
  - [Procedure](#procedure)
  - [Templates you can override](#templates-you-can-override)
- [Allowed exceptions](#allowed-exceptions)

## Admin pages

All under `src/Resources/views/admin/`. Every page passes `bundle: 'NowoAiGuardBundle'` (theme exceptions under
`nowo_ui_kit.theme.bundles.NowoAiGuardBundle`) and `layout: ui.layout` (null: UiKit's admin layout).

| Page | Template | Scaffold | Variables | Data blocks filled |
| --- | --- | --- | --- | --- |
| Overview | `overview.html.twig` | `page/dashboard` | `page` (`DashboardPage`), `breakdown` and `operators` (`Table`), `empty` | `nowo_ui_dashboard_cards` |
| Decisions | `decisions.html.twig` | `page/list` | `page` (`ListPage`), `next_cursor`, `query` | `nowo_ui_list_after` (pager) |
| Decision | `decision.html.twig` | `page/show` | `page` (`ShowPage`) | none |
| Catalog | `catalog.html.twig` | `page/list` | `page` (`ListPage`) | `nowo_ui_list_row` (state badge) |
| Zones | `zones.html.twig` | `page/list` | `page` (`ListPage`) | none |
| Zone | `zone.html.twig` | `page/show` | `page` (`ShowPage`), `dialog` | `nowo_ui_show_after` (dialog) |
| Settings | `settings.html.twig` | `page/list` | `page` (`ListPage`), `dialog` | `nowo_ui_list_after` (dialog) |
| Settings, read only | `read_only.html.twig` | `page/show` | `page` (`ShowPage`) | `nowo_ui_show_sections` |
| Allowlist | `allowlist.html.twig` | `page/list` | `page` (`ListPage`), `dialog`, `next_cursor`, `query` | `nowo_ui_list_after` (pager, dialog) |
| Change form | `form.html.twig` | `page/form` | `page` (`FormPage`), `preview`, `danger` | `nowo_ui_form_body` (preview, then the scaffold's form) |
| Appeals | `appeals.html.twig` | `page/list` | `page` (`ListPage`), `warnings`, `next_cursor`, `query` | `nowo_ui_list_filters` (warning), `nowo_ui_list_after` (pager) |
| Appeal | `appeal.html.twig` | `page/show` | `page` (`ShowPage`), `message`, `dialog` | `nowo_ui_show_after` (message, dialog) |
| Simulator | `simulator.html.twig` | `page/form` | `page` (`FormPage`), `result` | `nowo_ui_form_aside` (result) |

`form.html.twig` serves five forms: the mode of a zone, a setting, a new allow entry, the revocation of one, and the
approval or rejection of an appeal. It is the page without JavaScript and the deep link of the dialogs.

## Unique pages

- (none): every admin page extends a scaffold.

## Dialog fragments and partials

They are parts of a page, never a page of their own.

| Template | Use |
| --- | --- |
| `admin/_form_fragment.html.twig` | The body of the change dialog, for a dialog request; same variables as `admin/form.html.twig` |
| `admin/_read_only_fragment.html.twig` | The body of the dialog when the settings cannot be written; same variables as `admin/read_only.html.twig` |
| `admin/_preview.html.twig` | The 7-day preview of a zone mode (`preview`, `bundle`) |
| `admin/_read_only_hint.html.twig` | How to change a setting without a writer (`bundle`) |

## Public pages

The visitor sees these three. They are complete HTML documents and use neither UiKit nor the layout of the host
application, because the guard answers before your controllers run and UiKit is optional.

| Template | Variables |
| --- | --- |
| `blocked.html.twig` | `code`, `reference`, `appeal_url` |
| `challenge.html.twig` | `form`, `widget`, `error`, `code`, `reference`, `zone`, `action`, `return`, `field`, `appeal_url` |
| `appeal.html.twig` | `state`, `reference`, `form`, `widget`, `error`, `message_max`, `status_url`, `appeal` |

`challenge.html.twig` and `appeal.html.twig` render every field of their form in a loop, then the `widget` of the
challenge provider. So a field that a form type extension of the host application adds to `ChallengeType` or
`AppealType` appears without an override. Keep the loop and the widget in a copy: without the hidden fields or the
widget nobody can send the form.

**The bundle neither validates nor stores a field you add.** It reads only its own fields: the constraints of yours are
not checked, its value is not saved, and the appeal page shows it empty again after an error. So do not use one for
a consent or a second check. If you need its value, read it from the request in your own listener.

## Overrides

A file under `templates/bundles/NowoAiGuardBundle/` with the same path wins over the template of the bundle, always.
You then own a copy: a later release changes the bundle's file, not yours. So prefer, in this order:

1. The theme and the layout: `nowo_ui_kit.theme` and `ui.layout` restyle every admin page.
2. The texts: see [Translations](CONFIGURATION.md#translations).
3. One block of an admin page: extend the bundle's template by the name `@!NowoAiGuard` (without `Bundle`), which skips your
   own file:

   ```twig
   {# templates/bundles/NowoAiGuardBundle/admin/decision.html.twig #}
   {% extends '@!NowoAiGuard/admin/decision.html.twig' %}

   {% block nowo_ui_show_after %}
       {{ parent() }}
       <p>Your text</p>
   {% endblock %}
   ```

4. A whole copy, only when nothing else is enough.

### Procedure

1. Copy the file: `src/Resources/views/<path>` of the bundle to
   `templates/bundles/NowoAiGuardBundle/<path>` of the host application, with the same `<path>`.
2. Change it. Keep the forms, their loops, the `widget` and the `data-testid` values your tests use.
3. Run `php bin/console cache:clear`, and check the result with
   `php bin/console debug:twig @NowoAiGuardBundle/<path>`: your file is the first one.
4. After every upgrade, compare your copy with the bundle's file. [UPGRADING.md](UPGRADING.md) names the templates
   that changed.

### Templates you can override

| `<path>` | Shows |
| --- | --- |
| `blocked.html.twig` | The 403 page |
| `challenge.html.twig` | The challenge page |
| `appeal.html.twig` | The appeal form, its answers and the status page |
| `admin/overview.html.twig` | Totals of 7 and 30 days, breakdown, top operators |
| `admin/decisions.html.twig` | The stored decisions |
| `admin/decision.html.twig` | One decision |
| `admin/catalog.html.twig` | The range sources and their state |
| `admin/zones.html.twig` | The zones |
| `admin/zone.html.twig` | One zone |
| `admin/settings.html.twig` | The runtime settings |
| `admin/read_only.html.twig` | The page of a change that cannot be made here |
| `admin/allowlist.html.twig` | The allow entries |
| `admin/form.html.twig` | Every change form, as a page |
| `admin/appeals.html.twig` | The appeals |
| `admin/appeal.html.twig` | One appeal |
| `admin/simulator.html.twig` | The simulator |
| `admin/_form_fragment.html.twig` | Every change form, in the dialog |
| `admin/_read_only_fragment.html.twig` | The read-only notice, in the dialog |
| `admin/_preview.html.twig` | The preview of a zone mode |
| `admin/_read_only_hint.html.twig` | The hint of the read-only notice |

A page and its dialog fragment are two files: change `admin/form.html.twig` and `admin/_form_fragment.html.twig`
together, and the two read-only files together.

## Allowed exceptions

- (none): the contract test allows no extra class and ignores no missing translation.
