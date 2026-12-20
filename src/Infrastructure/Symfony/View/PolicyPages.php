<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\View;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryStatus;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\FormProfile;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\UiKitBundle\Twig\ThemeExtension;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\BackLink;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FilterField;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function is_array;
use function is_string;
use function substr;

/**
 * Builds the UiKit view models of the policy pages (0.2 S2): allow entries (list scaffold with the deferred create
 * and revoke dialogs), zones (list), one zone (show, with the deferred mode dialog), runtime settings (list, deferred
 * edit dialog) and the form page every dialog loads (the full page is the no-JavaScript path). Prefix entries show
 * the first 8 hex characters of their key only. Plain data in, immutable view models out; nothing is kept.
 */
final readonly class PolicyPages
{
    /** Id of the deferred dialog of each page (UiKit remote form dialog). */
    public const DIALOG = 'ai-guard-policy-dialog';

    /** Date format of the pages (UTC). */
    private const DATE = 'Y-m-d H:i';

    /**
     * Creates the builder.
     */
    public function __construct(private UrlGeneratorInterface $urls, private AdminPages $pages, private TranslatorInterface $translator, private ?string $layout = null)
    {
    }

    /**
     * The allowlist page.
     *
     * @param list<AllowEntry> $entries
     * @param callable(AllowEntry): bool $mayRevoke
     */
    public function allowlist(array $entries, FormView $filters, bool $filtered, bool $mayCreate, callable $mayRevoke, DateTimeImmutable $now, int $maxDays): ListPage
    {
        $rows   = [];
        $revoke = [];
        foreach ($entries as $entry) {
            $status = $entry->status($now);
            $rows[] = [
                'id'         => $entry->id,
                'created_at' => self::date($entry->createdAt),
                'kind'       => $entry->kind->value,
                'value'      => $entry->kind === AllowEntryKind::Prefix ? substr($entry->value, 0, 8) . '…' : $entry->value,
                'zone'       => $entry->zone,
                'tenant'     => $entry->tenant,
                'source'     => $entry->source->value,
                'status'     => $status->value,
                'expires_at' => self::date($entry->expiresAt),
                'reason'     => $entry->reason,
                'created_by' => $entry->createdBy,
            ];
            $revoke[$entry->id] = $status !== AllowEntryStatus::Revoked && $mayRevoke($entry);
        }
        $actions = [];
        if ($mayCreate) {
            $actions[] = $this->dialogOpener('create', 'ai_guard.admin.allow.new', $this->urls->generate(AiGuardRouteLoader::ALLOW_NEW), 'ai-guard-allow-new');
        }

        return new ListPage(
            new PageHeader(self::label('ai_guard.admin.allow.title'), self::label('ai_guard.admin.allow.intro', ['%max%' => $maxDays]), $actions, tabs: $this->pages->tabs(AiGuardRouteLoader::ALLOWLIST)),
            [
                new Column('created_at', self::label('ai_guard.admin.column.created_at'), required: true),
                new Column('kind', self::label('ai_guard.admin.allow.field.kind'), required: true),
                new Column('value', self::label('ai_guard.admin.allow.field.value'), required: true),
                new Column('zone', self::label('ai_guard.admin.column.zone')),
                new Column('tenant', self::label('ai_guard.admin.column.tenant'), priority: 3),
                new Column('source', self::label('ai_guard.admin.allow.field.source'), priority: 3),
                new Column('status', self::label('ai_guard.admin.allow.field.status'), required: true),
                new Column('expires_at', self::label('ai_guard.admin.allow.field.expires_at')),
                new Column('reason', self::label('ai_guard.admin.allow.field.reason'), priority: 2),
                new Column('created_by', self::label('ai_guard.admin.allow.field.created_by'), priority: 3),
            ],
            $rows,
            $filters,
            function (mixed $row) use ($revoke): array {
                $id = is_array($row) && is_string($row['id'] ?? null) ? $row['id'] : '';

                return ($revoke[$id] ?? false) ? [$this->dialogOpener('revoke', 'ai_guard.admin.allow.revoke', $this->urls->generate(AiGuardRouteLoader::ALLOW_REVOKE, ['id' => $id]), 'ai-guard-allow-revoke')] : [];
            },
            null,
            new EmptyState(self::label($filtered ? 'ai_guard.admin.allow.empty_filtered' : 'ai_guard.admin.allow.empty')),
            $filtered ? $this->urls->generate(AiGuardRouteLoader::ALLOWLIST) : null,
            bundle: AdminPages::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'ai-guard-allowlist'],
            filterFields: [
                'status' => new FilterField('status', width: 'sm'),
                'kind'   => new FilterField('kind', width: 'sm'),
                'zone'   => new FilterField('zone', width: 'sm'),
                'tenant' => new FilterField('tenant', width: 'sm', more: true),
            ],
            filtersSubmit: new Action('filter', self::label('ai_guard.admin.filter.submit')),
        );
    }

    /**
     * The zone list.
     *
     * @param list<array{zone: string, configured: string, override: ?string, effective: string, rules: int, default_action: string}> $zones
     */
    public function zones(array $zones, string $ceiling): ListPage
    {
        return new ListPage(
            new PageHeader(self::label('ai_guard.admin.zones.title'), self::label('ai_guard.admin.zones.intro', ['%mode%' => $ceiling]), tabs: $this->pages->tabs(AiGuardRouteLoader::ZONES)),
            [
                new Column('zone', self::label('ai_guard.admin.column.zone'), required: true),
                new Column('configured', self::label('ai_guard.admin.zones.configured'), required: true),
                new Column('override', self::label('ai_guard.admin.zones.override')),
                new Column('effective', self::label('ai_guard.admin.zones.effective'), required: true),
                new Column('rules', self::label('ai_guard.admin.zones.rules'), align: 'end', priority: 2),
                new Column('default_action', self::label('ai_guard.admin.zones.default_action'), priority: 2),
            ],
            $zones,
            rowActions: fn (mixed $row): array => [Action::view($this->urls->generate(AiGuardRouteLoader::ZONE, ['id' => is_array($row) ? $row['zone'] ?? null : null]), self::label('ai_guard.admin.action.view'))],
            empty: new EmptyState(self::label('ai_guard.admin.zones.empty')),
            bundle: AdminPages::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'ai-guard-zones'],
        );
    }

    /**
     * One zone.
     *
     * @param array{zone: string, configured: string, override: ?string, effective: string, rules: int, default_action: string} $zone
     */
    public function zone(array $zone, bool $mayChange, bool $writable): ShowPage
    {
        $actions = $mayChange && $writable ? [$this->dialogOpener('edit', 'ai_guard.admin.zones.change', $this->urls->generate(AiGuardRouteLoader::ZONE_MODE, ['id' => $zone['zone']]), 'ai-guard-zone-mode')] : [];

        return new ShowPage(
            new PageHeader(
                self::label('ai_guard.admin.zones.zone_title', ['%zone%' => $zone['zone']]),
                self::label($writable ? 'ai_guard.admin.zones.zone_intro' : 'ai_guard.admin.settings.read_only'),
                $actions,
                tabs: $this->pages->tabs(AiGuardRouteLoader::ZONES),
                back: new BackLink($this->urls->generate(AiGuardRouteLoader::ZONES), self::label('ai_guard.admin.zones.back')),
            ),
            [new DetailSection(self::label('ai_guard.admin.zones.mode'), [
                self::item('configured', $zone['configured']),
                self::item('override', $zone['override']),
                self::item('effective', $zone['effective']),
                self::item('rules', (string) $zone['rules']),
                self::item('default_action', $zone['default_action']),
            ])],
            [],
            AdminPages::BUNDLE,
            $this->layout,
            ['data-testid' => 'ai-guard-zone'],
        );
    }

    /**
     * The runtime settings page.
     *
     * @param list<array{key: string, value: string, default: string, source: string, writable: bool}> $settings
     */
    public function settings(array $settings, bool $mayChange, bool $anyWritable): ListPage
    {
        $editable = [];
        foreach ($settings as $setting) {
            $editable[$setting['key']] = $mayChange && $setting['writable'];
        }

        return new ListPage(
            new PageHeader(self::label('ai_guard.admin.settings.title'), self::label($anyWritable ? 'ai_guard.admin.settings.intro' : 'ai_guard.admin.settings.read_only'), tabs: $this->pages->tabs(AiGuardRouteLoader::SETTINGS)),
            [
                new Column('key', self::label('ai_guard.admin.settings.key'), required: true),
                new Column('value', self::label('ai_guard.admin.settings.value'), required: true),
                new Column('default', self::label('ai_guard.admin.settings.default'), priority: 2),
                new Column('source', self::label('ai_guard.admin.settings.source')),
            ],
            $settings,
            rowActions: function (mixed $row) use ($editable): array {
                $key = is_array($row) && is_string($row['key'] ?? null) ? $row['key'] : '';

                return ($editable[$key] ?? false) ? [$this->dialogOpener('edit', 'ai_guard.admin.settings.edit', $this->urls->generate(AiGuardRouteLoader::SETTING_EDIT, ['key' => $key]), 'ai-guard-setting-edit')] : [];
            },
            bundle: AdminPages::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'ai-guard-settings'],
        );
    }

    /**
     * The page (or dialog body) of a change form.
     *
     * @param array<string, float|int|string|null> $titleParams
     */
    public function form(string $title, array $titleParams, ?string $intro, FormView $form, string $submit, string $cancelHref, string $testid): FormPage
    {
        return new FormPage(
            new PageHeader(self::label($title, $titleParams), $intro === null ? null : self::label($intro), back: new BackLink($cancelHref, self::label('ai_guard.admin.form.back'))),
            $form,
            self::label($submit),
            $cancelHref,
            bundle: AdminPages::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => $testid],
        );
    }

    /**
     * The answer of a change route without a settings writer (Q-AG2-10): the change is made from the console.
     */
    public function readOnly(string $back): ShowPage
    {
        return new ShowPage(
            new PageHeader(self::label('ai_guard.admin.settings.read_only_title'), self::label('ai_guard.admin.settings.read_only'), back: new BackLink($back, self::label('ai_guard.admin.form.back'))),
            [],
            [],
            AdminPages::BUNDLE,
            $this->layout,
            ['data-testid' => 'ai-guard-read-only'],
        );
    }

    /**
     * A deferred-dialog opener: a plain link to the form page (the no-JavaScript path) that the dialog loads.
     */
    public function dialogOpener(string $kind, string $label, string $href, string $testid): Action
    {
        return new Action($kind, self::label($label), $href, attributes: ['data-testid' => $testid] + ThemeExtension::remoteFormOpener(self::DIALOG, $this->translator->trans($label, [], FormProfile::DOMAIN), false, $href));
    }

    /**
     * A label of the bundle's domain.
     *
     * @param array<string, float|int|string|null> $params
     */
    private static function label(string $key, array $params = []): Label
    {
        return AdminPages::label($key, $params);
    }

    /**
     * A detail item of the zone page.
     */
    private static function item(string $field, ?string $value): DetailItem
    {
        return new DetailItem(self::label('ai_guard.admin.zones.' . $field), $value, attributes: ['data-field' => $field]);
    }

    /**
     * A date in UTC.
     */
    private static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::DATE);
    }
}
