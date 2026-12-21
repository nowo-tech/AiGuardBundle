<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\View;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\AiGuardBundle\Application\Admin\Overview;
use Nowo\AiGuardBundle\Application\Catalog\SourceStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\FormProfile;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\AreaNav;
use Nowo\UiKitBundle\View\AreaNavItem;
use Nowo\UiKitBundle\View\BackLink;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\DashboardPage;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FilterField;
use Nowo\UiKitBundle\View\KpiTile;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\ShowPage;
use Nowo\UiKitBundle\View\Table;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function implode;
use function is_array;
use function parse_url;

use const PHP_URL_HOST;

/**
 * Builds the UiKit view models of the admin pages (REQ-UI-003): overview (dashboard scaffold), decisions (list
 * scaffold, keyset pager), decision (show scaffold) and catalog (list scaffold). Plain data in, immutable view models
 * out; nothing is kept (worker safe). No address and no full hash is ever shown: the IP-prefix hash is cut to 8 hex
 * characters, the User-Agent hash is not shown, the User-Agent excerpt only for bot classes.
 */
final readonly class AdminPages
{
    /** `data-nowo-ui-bundle` of the pages (per-bundle theme exceptions). */
    public const BUNDLE = 'NowoAiGuardBundle';

    /** Date format of the pages (UTC). */
    private const DATE = 'Y-m-d H:i:s';

    /**
     * @param string|null $layout `ui.layout` (null: UiKit's admin layout)
     * @param bool $allowlist whether the allowlist page exists (`allowlist.database`)
     */
    public function __construct(private UrlGeneratorInterface $urls, private ?string $layout = null, private bool $allowlist = false, private bool $appeals = false, private bool $simulator = false)
    {
    }

    /**
     * The overview page: KPI tiles (7 days, 30 days as hint) and the two tables of the cards.
     *
     * @return array{page: DashboardPage, breakdown: Table, operators: Table, empty: EmptyState}
     */
    public function overview(Overview $overview, string $catalogHealth): array
    {
        $page = new DashboardPage(
            new PageHeader(self::label('ai_guard.admin.overview.title'), self::label('ai_guard.admin.overview.intro', ['%day%' => $overview->today]), tabs: $this->tabs(AiGuardRouteLoader::OVERVIEW)),
            [
                self::kpi('hits', $overview->hits),
                self::kpi('blocked', $overview->blocked, $this->urls->generate(AiGuardRouteLoader::DECISIONS, ['action' => 'block'])),
                self::kpi('would_block', $overview->wouldBlock, $this->urls->generate(AiGuardRouteLoader::DECISIONS, ['would' => 'block']), $overview->wouldBlock[7] > 0 ? 'warning' : 'neutral'),
                self::kpi('would_challenge', $overview->wouldChallenge, $this->urls->generate(AiGuardRouteLoader::DECISIONS, ['would' => 'challenge'])),
                self::kpi('spoofed', $overview->spoofed, $this->urls->generate(AiGuardRouteLoader::DECISIONS, ['class' => VerdictClass::SpoofedBot->value]), $overview->spoofed[7] > 0 ? 'danger' : 'neutral'),
                new KpiTile(
                    self::label('ai_guard.admin.overview.kpi.catalog'),
                    $catalogHealth,
                    self::label('ai_guard.admin.catalog.health.' . $catalogHealth),
                    $this->urls->generate(AiGuardRouteLoader::CATALOG),
                    $catalogHealth === 'ok' ? 'success' : 'warning',
                ),
            ],
            self::BUNDLE,
            $this->layout,
            ['data-testid' => 'ai-guard-overview'],
        );
        $breakdown = new Table(
            [
                new Column('zone', self::label('ai_guard.admin.column.zone'), required: true),
                new Column('verdict_class', self::label('ai_guard.admin.column.class'), required: true),
                new Column('action', self::label('ai_guard.admin.column.action'), required: true),
                new Column('hits_7', self::label('ai_guard.admin.column.hits_7'), align: 'end'),
                new Column('hits_30', self::label('ai_guard.admin.column.hits_30'), align: 'end'),
                new Column('would_7', self::label('ai_guard.admin.column.would_7'), align: 'end', priority: 2),
            ],
            $overview->breakdown,
            caption: self::label('ai_guard.admin.overview.breakdown'),
            captionVisible: false,
            bundle: self::BUNDLE,
            attributes: ['data-testid' => 'ai-guard-breakdown'],
        );
        $operators = new Table(
            [
                new Column('operator', self::label('ai_guard.admin.column.operator'), required: true),
                new Column('hits_7', self::label('ai_guard.admin.column.hits_7'), align: 'end'),
                new Column('hits_30', self::label('ai_guard.admin.column.hits_30'), align: 'end'),
            ],
            $overview->topOperators,
            fn (mixed $row): array => [Action::view($this->urls->generate(AiGuardRouteLoader::DECISIONS, ['operator' => is_array($row) ? $row['operator'] ?? null : null]), self::label('ai_guard.admin.action.decisions'))],
            caption: self::label('ai_guard.admin.overview.operators'),
            captionVisible: false,
            bundle: self::BUNDLE,
            attributes: ['data-testid' => 'ai-guard-operators'],
        );

        return ['page' => $page, 'breakdown' => $breakdown, 'operators' => $operators, 'empty' => new EmptyState(null, self::label('ai_guard.admin.overview.empty'))];
    }

    /**
     * The decision list.
     */
    public function decisions(DecisionPage $decisions, FormView $filters, bool $filtered): ListPage
    {
        $rows = [];
        foreach ($decisions->rows as $row) {
            $rows[] = [
                'id'            => $row->id,
                'created_at'    => self::date($row->createdAt),
                'reference'     => $row->reference,
                'zone'          => $row->zone,
                'tenant'        => $row->tenant,
                'verdict_class' => $row->verdictClass,
                'operator'      => $row->operatorId,
                'action'        => $row->action,
                'would_action'  => $row->wouldAction === $row->action ? null : $row->wouldAction,
                'reason'        => $row->reasonCode,
            ];
        }

        return new ListPage(
            new PageHeader(self::label('ai_guard.admin.decisions.title'), self::label('ai_guard.admin.decisions.intro'), tabs: $this->tabs(AiGuardRouteLoader::DECISIONS)),
            [
                new Column('created_at', self::label('ai_guard.admin.column.created_at'), required: true),
                new Column('reference', self::label('ai_guard.admin.column.reference'), required: true),
                new Column('zone', self::label('ai_guard.admin.column.zone')),
                new Column('tenant', self::label('ai_guard.admin.column.tenant'), priority: 3),
                new Column('verdict_class', self::label('ai_guard.admin.column.class'), required: true),
                new Column('operator', self::label('ai_guard.admin.column.operator'), priority: 2),
                new Column('action', self::label('ai_guard.admin.column.action'), required: true),
                new Column('would_action', self::label('ai_guard.admin.column.would_action'), priority: 2),
                new Column('reason', self::label('ai_guard.admin.column.reason'), priority: 3),
            ],
            $rows,
            $filters,
            fn (mixed $row): array => [Action::view($this->urls->generate(AiGuardRouteLoader::DECISION, ['id' => is_array($row) ? $row['id'] ?? null : null]), self::label('ai_guard.admin.action.view'))],
            null,
            new EmptyState(self::label($filtered ? 'ai_guard.admin.decisions.empty_filtered' : 'ai_guard.admin.decisions.empty')),
            $filtered ? $this->urls->generate(AiGuardRouteLoader::DECISIONS) : null,
            bundle: self::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'ai-guard-decisions'],
            filterFields: [
                'q'        => new FilterField('q', width: 'md'),
                'zone'     => new FilterField('zone', width: 'sm'),
                'class'    => new FilterField('class', width: 'md'),
                'operator' => new FilterField('operator', width: 'sm', more: true),
                'action'   => new FilterField('action', width: 'sm'),
                'would'    => new FilterField('would', width: 'sm', more: true),
                'tenant'   => new FilterField('tenant', width: 'sm', more: true),
                'from'     => new FilterField('from', width: 'sm', more: true),
                'to'       => new FilterField('to', width: 'sm', more: true),
            ],
            filtersSubmit: new Action('filter', self::label('ai_guard.admin.filter.submit')),
        );
    }

    /**
     * The decision page.
     */
    public function decision(StoredDecision $decision): ShowPage
    {
        $class = VerdictClass::tryFrom($decision->verdictClass);
        $title = $decision->reference ?? $decision->id;

        return new ShowPage(
            new PageHeader(
                self::label('ai_guard.admin.decision.title', ['%reference%' => $title]),
                self::label('ai_guard.admin.decision.intro'),
                tabs: $this->tabs(AiGuardRouteLoader::DECISIONS),
                back: new BackLink($this->urls->generate(AiGuardRouteLoader::DECISIONS), self::label('ai_guard.admin.decision.back')),
            ),
            [
                new DetailSection(self::label('ai_guard.admin.decision.outcome'), [
                    self::item('reference', $decision->reference),
                    self::item('created_at', self::date($decision->createdAt)),
                    self::item('zone', $decision->zone),
                    self::item('tenant', $decision->tenant),
                    self::item('action', $decision->action),
                    self::item('would_action', $decision->wouldAction),
                    self::item('reason', $decision->reasonCode),
                    self::item('rule', $decision->ruleRef),
                ]),
                new DetailSection(self::label('ai_guard.admin.decision.verdict'), [
                    self::item('class', $decision->verdictClass),
                    self::item('operator', $decision->operatorId),
                    self::item('entry', $decision->entryId),
                    self::item('purpose', $decision->purpose),
                    self::item('band', $decision->band),
                    self::item('evidence', $decision->evidence === [] ? null : implode(', ', $decision->evidence)),
                    self::item('catalog_version', $decision->catalogVersion),
                ]),
                new DetailSection(self::label('ai_guard.admin.decision.request'), [
                    self::item('prefix_hash', $decision->prefixHashShort() . '…'),
                    self::item('key_epoch', $decision->keyEpoch),
                    self::item('ua_excerpt', $class?->isBot() === true ? $decision->uaExcerpt : null),
                    self::item('route', $decision->routeName),
                    self::item('correlation', $decision->correlationId),
                ]),
            ],
            [self::item('id', $decision->id)],
            self::BUNDLE,
            $this->layout,
            ['data-testid' => 'ai-guard-decision'],
        );
    }

    /**
     * The catalog status page.
     *
     * @param list<SourceStatus> $sources
     */
    public function catalog(array $sources, string $health, string $dataVersion): ListPage
    {
        $rows = [];
        foreach ($sources as $source) {
            $rows[] = [
                'source'      => (string) parse_url($source->url, PHP_URL_HOST),
                'url'         => $source->url,
                'format'      => $source->format,
                'entries'     => implode(', ', $source->entries),
                'accepted_at' => $source->acceptedAt === null ? null : self::date($source->acceptedAt),
                'networks'    => $source->networks,
                'last_sync'   => $source->lastState === null ? null : $source->lastState->status . ' · ' . self::date($source->lastState->checkedAt),
                'error'       => $source->lastState?->errorCode,
                'state'       => $source->supported ? ($source->stale ? 'stale' : 'fresh') : 'unsupported',
            ];
        }

        return new ListPage(
            new PageHeader(
                self::label('ai_guard.admin.catalog.title'),
                self::label('ai_guard.admin.catalog.intro', ['%version%' => $dataVersion, '%health%' => $health]),
                tabs: $this->tabs(AiGuardRouteLoader::CATALOG),
            ),
            [
                new Column('source', self::label('ai_guard.admin.column.source'), required: true),
                new Column('format', self::label('ai_guard.admin.column.format'), priority: 2),
                new Column('entries', self::label('ai_guard.admin.column.entries'), priority: 2),
                new Column('accepted_at', self::label('ai_guard.admin.column.accepted_at'), required: true),
                new Column('networks', self::label('ai_guard.admin.column.networks'), align: 'end'),
                new Column('last_sync', self::label('ai_guard.admin.column.last_sync')),
                new Column('error', self::label('ai_guard.admin.column.error'), priority: 2),
                new Column('state', self::label('ai_guard.admin.column.state'), required: true),
            ],
            $rows,
            empty: new EmptyState(self::label('ai_guard.admin.catalog.empty')),
            bundle: self::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'ai-guard-catalog'],
        );
    }

    /**
     * The area navigation of the pages.
     */
    public function tabs(string $current): AreaNav
    {
        $items = [];
        $tabs  = [AiGuardRouteLoader::OVERVIEW => 'overview', AiGuardRouteLoader::DECISIONS => 'decisions', AiGuardRouteLoader::ZONES => 'zones']
            + ($this->allowlist ? [AiGuardRouteLoader::ALLOWLIST => 'allowlist'] : [])
            + ($this->appeals ? [AiGuardRouteLoader::APPEALS => 'appeals'] : [])
            + [AiGuardRouteLoader::SETTINGS => 'settings', AiGuardRouteLoader::CATALOG => 'catalog']
            + ($this->simulator ? [AiGuardRouteLoader::SIMULATOR => 'simulator'] : []);
        foreach ($tabs as $route => $key) {
            $items[] = new AreaNavItem(self::label('ai_guard.admin.nav.' . $key), $this->urls->generate($route), $route === $current);
        }

        return new AreaNav($items, self::label('ai_guard.admin.nav.label'));
    }

    /**
     * A label of the bundle's domain.
     *
     * @param array<string, float|int|string|null> $params
     */
    public static function label(string $key, array $params = []): Label
    {
        return new Label($key, FormProfile::DOMAIN, $params);
    }

    /**
     * A KPI tile of the overview: the 7-day count, the 30-day count as hint.
     *
     * @param array{7: int, 30: int} $counts
     */
    private static function kpi(string $key, array $counts, ?string $href = null, string $variant = 'neutral'): KpiTile
    {
        return new KpiTile(self::label('ai_guard.admin.overview.kpi.' . $key), $counts[7], self::label('ai_guard.admin.overview.kpi.hint_30', ['%count%' => $counts[30]]), $href, $variant);
    }

    /**
     * A detail item of the decision page.
     */
    private static function item(string $field, ?string $value): DetailItem
    {
        return new DetailItem(self::label('ai_guard.admin.field.' . $field), $value, attributes: ['data-field' => $field]);
    }

    /**
     * A date in UTC.
     */
    private static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::DATE) . ' UTC';
    }
}
