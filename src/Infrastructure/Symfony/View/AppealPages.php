<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\View;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Appeal\RuleAcceptance;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\BackLink;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FilterField;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function is_array;
use function is_string;
use function round;

/**
 * Builds the UiKit view models of the appeal pages (0.2 S4): the queue (list scaffold, keyset pager, the rules whose
 * appeals are often accepted) and one appeal (show scaffold: the decision summary, whether the appellant's network is
 * the decision's, the review, the approve / reject dialogs). The message is not a detail item: the template prints it
 * escaped as preformatted text (never HTML, links never made clickable). No address and no full hash is shown.
 * Plain data in, immutable view models out; nothing is kept.
 */
final readonly class AppealPages
{
    /** Date format of the pages (UTC). */
    private const DATE = 'Y-m-d H:i';

    /**
     * Creates the builder.
     */
    public function __construct(private UrlGeneratorInterface $urls, private AdminPages $pages, private PolicyPages $policy, private ?string $layout = null)
    {
    }

    /**
     * The queue.
     *
     * @param list<Appeal> $appeals
     */
    public function appeals(array $appeals, FormView $filters, bool $filtered): ListPage
    {
        $rows = [];
        foreach ($appeals as $appeal) {
            $rows[] = [
                'id'          => $appeal->id,
                'created_at'  => self::date($appeal->createdAt),
                'reference'   => $appeal->reference,
                'status'      => $appeal->status->value,
                'zone'        => $appeal->zone,
                'tenant'      => $appeal->tenant,
                'class'       => $appeal->verdictClass,
                'rule'        => $appeal->ruleRef,
                'submissions' => $appeal->submissions,
            ];
        }

        return new ListPage(
            new PageHeader(self::label('ai_guard.admin.appeals.title'), self::label('ai_guard.admin.appeals.intro'), tabs: $this->pages->tabs(AiGuardRouteLoader::APPEALS)),
            [
                new Column('created_at', self::label('ai_guard.admin.column.created_at'), required: true),
                new Column('reference', self::label('ai_guard.admin.column.reference'), required: true),
                new Column('status', self::label('ai_guard.admin.appeals.field.status'), required: true),
                new Column('zone', self::label('ai_guard.admin.column.zone')),
                new Column('tenant', self::label('ai_guard.admin.column.tenant'), priority: 3),
                new Column('class', self::label('ai_guard.admin.column.class'), priority: 2),
                new Column('rule', self::label('ai_guard.admin.field.rule'), priority: 2),
                new Column('submissions', self::label('ai_guard.admin.appeals.field.submissions'), align: 'end', priority: 3),
            ],
            $rows,
            $filters,
            fn (mixed $row): array => [Action::view($this->urls->generate(AiGuardRouteLoader::APPEAL, ['id' => is_array($row) && is_string($row['id'] ?? null) ? $row['id'] : '']), self::label('ai_guard.admin.action.view'))],
            null,
            new EmptyState(self::label($filtered ? 'ai_guard.admin.appeals.empty_filtered' : 'ai_guard.admin.appeals.empty')),
            $filtered ? $this->urls->generate(AiGuardRouteLoader::APPEALS) : null,
            bundle: AdminPages::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'ai-guard-appeals'],
            filterFields: [
                'q'      => new FilterField('q', width: 'md'),
                'status' => new FilterField('status', width: 'sm'),
                'zone'   => new FilterField('zone', width: 'sm'),
                'tenant' => new FilterField('tenant', width: 'sm', more: true),
            ],
            filtersSubmit: new Action('filter', self::label('ai_guard.admin.filter.submit')),
        );
    }

    /**
     * The rules whose appeals were accepted more often than {@see RuleAcceptance::WARN_ABOVE} (contract section 18),
     * as rows of the warning on the queue.
     *
     * @param list<RuleAcceptance> $acceptance
     *
     * @return list<array{rule: string, approved: int, resolved: int, percent: float}>
     */
    public static function warnings(array $acceptance): array
    {
        $rows = [];
        foreach ($acceptance as $rule) {
            if ($rule->needsTuning()) {
                $rows[] = ['rule' => $rule->ruleRef ?? '—', 'approved' => $rule->approved, 'resolved' => $rule->resolved, 'percent' => round($rule->rate() * 100)];
            }
        }

        return $rows;
    }

    /**
     * One appeal.
     *
     * @param bool|null $sameNetwork whether the appellant's network is the decision's (null: unknown)
     */
    public function appeal(Appeal $appeal, ?StoredDecision $decision, ?bool $sameNetwork, bool $mayDecide): ShowPage
    {
        $actions = [];
        if ($mayDecide && $appeal->status === AppealStatus::Open) {
            $actions[] = $this->policy->dialogOpener('custom', 'ai_guard.admin.appeals.approve', $this->urls->generate(AiGuardRouteLoader::APPEAL_DECIDE, ['id' => $appeal->id, 'verdict' => 'approve']), 'ai-guard-appeal-approve');
            $actions[] = $this->policy->dialogOpener('custom', 'ai_guard.admin.appeals.reject', $this->urls->generate(AiGuardRouteLoader::APPEAL_DECIDE, ['id' => $appeal->id, 'verdict' => 'reject']), 'ai-guard-appeal-reject');
        }
        $zone = $appeal->zone ?? $decision?->zone;

        return new ShowPage(
            new PageHeader(
                self::label('ai_guard.admin.appeals.appeal_title', ['%reference%' => $appeal->reference]),
                self::label('ai_guard.admin.appeals.appeal_intro'),
                $actions,
                tabs: $this->pages->tabs(AiGuardRouteLoader::APPEALS),
                back: new BackLink($this->urls->generate(AiGuardRouteLoader::APPEALS), self::label('ai_guard.admin.appeals.back')),
            ),
            [
                new DetailSection(self::label('ai_guard.admin.appeals.section.appeal'), [
                    self::item('status', $appeal->status->value),
                    self::item('created_at', self::date($appeal->createdAt)),
                    self::item('submissions', (string) $appeal->submissions),
                    self::item('contact', $appeal->contactEmail),
                    self::item('network', self::network($sameNetwork)),
                ]),
                new DetailSection(self::label('ai_guard.admin.appeals.section.decision'), [
                    new DetailItem(self::label('ai_guard.admin.field.reference'), $appeal->reference, $decision instanceof StoredDecision ? $this->urls->generate(AiGuardRouteLoader::DECISION, ['id' => $decision->id]) : null, attributes: ['data-field' => 'decision']),
                    new DetailItem(self::label('ai_guard.admin.field.zone'), $zone, $zone === null ? null : $this->urls->generate(AiGuardRouteLoader::ZONE, ['id' => $zone]), attributes: ['data-field' => 'zone']),
                    self::decisionItem('tenant', $appeal->tenant ?? $decision?->tenant),
                    self::decisionItem('class', $appeal->verdictClass ?? $decision?->verdictClass),
                    self::decisionItem('operator', $appeal->operatorId ?? $decision?->operatorId),
                    self::decisionItem('action', $appeal->action ?? $decision?->action),
                    self::decisionItem('reason', $appeal->reasonCode ?? $decision?->reasonCode),
                    self::decisionItem('rule', $appeal->ruleRef ?? $decision?->ruleRef),
                ]),
                new DetailSection(self::label('ai_guard.admin.appeals.section.review'), [
                    self::item('resolved_at', $appeal->resolvedAt instanceof DateTimeImmutable ? self::date($appeal->resolvedAt) : null),
                    self::item('resolved_by', $appeal->resolvedBy),
                    self::item('reply', $appeal->resolutionNote),
                    new DetailItem(self::label('ai_guard.admin.appeals.field.allow_entry'), $appeal->allowEntryId, $appeal->allowEntryId === null ? null : $this->urls->generate(AiGuardRouteLoader::ALLOWLIST), attributes: ['data-field' => 'allow_entry']),
                ]),
            ],
            [self::item('id', $appeal->id)],
            AdminPages::BUNDLE,
            $this->layout,
            ['data-testid' => 'ai-guard-appeal', 'data-status' => $appeal->status->value],
        );
    }

    /**
     * The label key of the network comparison.
     */
    private static function network(?bool $same): Label
    {
        return self::label('ai_guard.admin.appeals.network.' . ($same === null ? 'unknown' : ($same ? 'same' : 'other')));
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
     * A detail item of the appeal.
     */
    private static function item(string $field, Label|string|null $value): DetailItem
    {
        return new DetailItem(self::label('ai_guard.admin.appeals.field.' . $field), $value, attributes: ['data-field' => $field]);
    }

    /**
     * A detail item of the decision summary.
     */
    private static function decisionItem(string $field, ?string $value): DetailItem
    {
        return new DetailItem(self::label('ai_guard.admin.field.' . $field), $value, attributes: ['data-field' => $field]);
    }

    /**
     * A date in UTC.
     */
    private static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::DATE);
    }
}
