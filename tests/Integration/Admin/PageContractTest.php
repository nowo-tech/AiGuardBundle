<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Admin;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Admin\Overview;
use Nowo\AiGuardBundle\Application\Catalog\SourceStatus;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AllowEntryFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AllowEntryType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealDecisionType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\ConfirmChangeType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\DecisionFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\SimulatorType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AdminPages;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AppealPages;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\PolicyPages;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\UiKitBundle\Test\PageContractTestCase;
use Nowo\UiKitBundle\Test\PageFixture;
use Nowo\UiKitBundle\View\DetailItem;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function assert;
use function dirname;
use function str_repeat;

/**
 * REQ-UI-003: every admin page extends a UiKit scaffold, fills the canonical blocks, prints framework classes only
 * through theme slots, keeps the hidden fields of its forms and has no missing translation (UiKit
 * PageContractTestCase). The view models are built as the controllers do; the FormViews come from the bundle's form
 * types in a booted test kernel. Dialog fragments and the public pages are not admin pages (docs/TEMPLATES.md).
 */
final class PageContractTest extends PageContractTestCase
{
    /** Id of the stored decision, the appeal and the allow entry. */
    private const ID = '0194f1c2-7a3b-7c4d-8e5f-0123456789ab';

    /** Configured zone ids. */
    private const ZONES = ['kb', 'api'];

    public static function pageFixtures(): iterable
    {
        [$forms, $urls, $translator] = self::services();
        $pages                       = new AdminPages($urls, null, true, true, true);
        $policy                      = new PolicyPages($urls, $pages, $translator);
        $appeals                     = new AppealPages($urls, $pages, $policy);
        $now                         = new DateTimeImmutable('2026-12-17 10:00:00');
        $decision                    = self::decision($now);

        yield from self::viewPages($forms, $pages, $decision, $now);
        yield from self::policyPages($forms, $policy, $now);
        yield from self::formPages($forms, $policy);
        yield from self::appealPages($forms, $appeals, $decision, $now);
    }

    protected static function templatePaths(): array
    {
        $views = dirname(__DIR__, 3) . '/src/Resources/views';

        return ['NowoAiGuardBundle' => $views, '!NowoAiGuardBundle' => $views];
    }

    protected static function translationDirs(): array
    {
        return [dirname(__DIR__, 3) . '/src/Resources/translations'];
    }

    protected static function templatesDocument(): string
    {
        return dirname(__DIR__, 3) . '/docs/TEMPLATES.md';
    }

    protected static function strictMissingTranslations(): bool
    {
        return true;
    }

    /**
     * Overview, decisions and catalog.
     *
     * @return iterable<string, PageFixture>
     */
    private static function viewPages(FormFactoryInterface $forms, AdminPages $pages, StoredDecision $decision, DateTimeImmutable $now): iterable
    {
        $counts = [7 => 12, 30 => 40];
        $none   = [7 => 0, 30 => 0];
        yield 'overview' => self::page('overview', $pages->overview(new Overview(
            '2026-12-17',
            $counts,
            $counts,
            $counts,
            $none,
            $counts,
            [['zone' => 'kb', 'verdict_class' => 'spoofed_bot', 'action' => 'block', 'hits_7' => 12, 'hits_30' => 40, 'would_7' => 2]],
            [['operator' => 'acme', 'hits_7' => 12, 'hits_30' => 40]],
        ), 'ok'));
        yield 'overview (empty)' => self::page('overview', $pages->overview(new Overview('2026-12-17', $none, $none, $none, $none, $none, [], []), 'degraded'));

        $filters = $forms->createNamed('', DecisionFilterType::class, [], ['zones' => self::ZONES])->createView();
        yield 'decisions' => self::page('decisions', ['page' => $pages->decisions(new DecisionPage([$decision]), $filters, false), 'next_cursor' => 'abc', 'query' => ['zone' => 'kb']]);
        yield 'decisions (empty, filtered)' => self::page('decisions', ['page' => $pages->decisions(new DecisionPage([]), $filters, true), 'next_cursor' => null, 'query' => []]);
        yield 'decision' => self::page('decision', ['page' => $pages->decision($decision)]);

        $url     = 'https://ranges.example.com/bot.json';
        $sources = [
            new SourceStatus($url, 'prefixes_json', ['acme.trainbot'], $now, 12, new CatalogState($url, 'v1', $now, CatalogState::OK, 'h', 12), false),
            new SourceStatus($url, 'prefixes_json', ['acme.searchbot'], $now, 3, new CatalogState($url, 'v1', $now, CatalogState::FAILED, null, 0, 'RANGES_FETCH_FAILED'), true),
            new SourceStatus($url, 'cidr_text', ['acme.oldbot'], null, 0, null, false, false),
        ];
        yield 'catalog' => self::page('catalog', ['page' => $pages->catalog($sources, 'degraded', 'v1')]);
        yield 'catalog (empty)' => self::page('catalog', ['page' => $pages->catalog([], 'ok', 'v1')]);
    }

    /**
     * Zones, settings and the allowlist.
     *
     * @return iterable<string, PageFixture>
     */
    private static function policyPages(FormFactoryInterface $forms, PolicyPages $policy, DateTimeImmutable $now): iterable
    {
        $zone = ['zone' => 'kb', 'configured' => 'enforce', 'override' => 'observe', 'effective' => 'observe', 'rules' => 3, 'default_action' => 'allow'];
        yield 'zones' => self::page('zones', ['page' => $policy->zones([$zone], 'enforce')]);
        yield 'zones (empty)' => self::page('zones', ['page' => $policy->zones([], 'observe')]);
        yield 'zone' => self::page('zone', ['page' => $policy->zone($zone, true, true), 'dialog' => PolicyPages::DIALOG]);
        yield 'zone (read only)' => self::page('zone', ['page' => $policy->zone($zone, true, false), 'dialog' => PolicyPages::DIALOG]);

        $settings = [
            ['key' => 'mode', 'value' => 'enforce', 'default' => 'observe', 'source' => 'db', 'writable' => true],
            ['key' => 'decisions.sample_rate', 'value' => '0.5', 'default' => '0', 'source' => 'env', 'writable' => false],
        ];
        yield 'settings' => self::page('settings', ['page' => $policy->settings($settings, true, true), 'dialog' => PolicyPages::DIALOG]);
        yield 'settings (read only)' => self::page('settings', ['page' => $policy->settings($settings, false, false), 'dialog' => PolicyPages::DIALOG]);
        yield 'read only' => self::page('read_only', ['page' => $policy->readOnly('/admin/ai-guard/settings')]);

        $entry   = new AllowEntry(self::ID, AllowEntryKind::Operator, 'acme', 'kb', null, 'Agreed <b>access</b>', AllowEntrySource::Manual, null, 'admin', $now, $now->modify('+30 days'));
        $filters = $forms->createNamed('', AllowEntryFilterType::class, [], ['zones' => self::ZONES])->createView();
        yield 'allowlist' => self::page('allowlist', ['page' => $policy->allowlist([$entry], $filters, false, true, static fn (AllowEntry $entry): bool => true, $now, 90), 'dialog' => PolicyPages::DIALOG, 'next_cursor' => 'abc', 'query' => []]);
        yield 'allowlist (viewer, empty, filtered)' => self::page('allowlist', ['page' => $policy->allowlist([], $filters, true, false, static fn (AllowEntry $entry): bool => false, $now, 90), 'dialog' => PolicyPages::DIALOG, 'next_cursor' => null, 'query' => []]);
    }

    /**
     * The change forms (the full page of the deferred dialogs) and the simulator.
     *
     * @return iterable<string, PageFixture>
     */
    private static function formPages(FormFactoryInterface $forms, PolicyPages $policy): iterable
    {
        $mode = $forms->createNamed('ai_guard_zone_mode', ConfirmChangeType::class, ['expected' => 'f', 'value' => 'observe'], [
            'choices'     => ['ai_guard.admin.zones.mode_observe' => 'observe', 'ai_guard.admin.zones.mode_enforce' => 'enforce'],
            'value_label' => 'ai_guard.admin.zones.new_mode',
        ])->createView();
        $modePage = $policy->form('ai_guard.admin.zones.change_title', ['%zone%' => 'kb'], 'ai_guard.admin.zones.change_intro', $mode, 'ai_guard.admin.zones.change', '/back', 'ai-guard-zone-mode-form');
        yield 'form (zone mode)' => self::page('form', ['page' => $modePage, 'preview' => ['hits' => 12, 'would' => ['block' => 3]], 'danger' => false]);
        yield 'form (zone mode, nothing would change)' => self::page('form', ['page' => $modePage, 'preview' => ['hits' => 0, 'would' => []], 'danger' => false]);

        $setting = $forms->createNamed('ai_guard_setting', ConfirmChangeType::class, ['expected' => 'f', 'value' => '30'], ['text' => true, 'value_label' => 'ai_guard.admin.settings.new_value'])->createView();
        yield 'form (setting)' => self::page('form', ['page' => $policy->form('ai_guard.admin.settings.edit_title', ['%key%' => 'retention.decisions_days'], 'ai_guard.admin.settings.edit_intro', $setting, 'ai_guard.admin.settings.save', '/back', 'ai-guard-setting-form'), 'preview' => null, 'danger' => false]);

        $allow = $forms->createNamed('ai_guard_allow', AllowEntryType::class, ['days' => 30], ['zones' => self::ZONES, 'max_days' => 90])->createView();
        yield 'form (new allow entry)' => self::page('form', ['page' => $policy->form('ai_guard.admin.allow.new', [], 'ai_guard.admin.allow.new_intro', $allow, 'ai_guard.admin.allow.create', '/back', 'ai-guard-allow-form'), 'preview' => null, 'danger' => false]);

        $revoke = $forms->createNamed('ai_guard_allow_revoke', ConfirmChangeType::class, ['expected' => '1'])->createView();
        yield 'form (revoke)' => self::page('form', ['page' => $policy->form('ai_guard.admin.allow.revoke_title', ['%kind%' => 'operator', '%reason%' => 'Agreed'], 'ai_guard.admin.allow.revoke_intro', $revoke, 'ai_guard.admin.allow.revoke', '/back', 'ai-guard-allow-revoke-form'), 'preview' => null, 'danger' => true]);

        foreach (['approve', 'reject'] as $verdict) {
            $form = $forms->createNamed('ai_guard_appeal_' . $verdict, AppealDecisionType::class, ['expected' => '1'], ['approve' => $verdict === 'approve', 'zones' => self::ZONES, 'max_days' => 90])->createView();
            yield 'form (' . $verdict . ' appeal)' => self::page('form', ['page' => $policy->form('ai_guard.admin.appeals.' . $verdict . '_title', ['%reference%' => 'ABCDEFGH12'], 'ai_guard.admin.appeals.' . $verdict . '_intro', $form, 'ai_guard.admin.appeals.' . $verdict, '/back', 'ai-guard-appeal-' . $verdict . '-form'), 'preview' => null, 'danger' => $verdict === 'reject']);
        }

        $simulator = $forms->createNamed('ai_guard_simulator', SimulatorType::class, ['method' => 'GET', 'path' => '/'])->createView();
        $page      = $policy->form('ai_guard.admin.simulator.title', [], 'ai_guard.admin.simulator.intro', $simulator, 'ai_guard.admin.simulator.submit', '/back', 'ai-guard-simulator');
        yield 'simulator' => self::page('simulator', ['page' => $page, 'result' => null]);
        yield 'simulator (result)' => self::page('simulator', ['page' => $page, 'result' => ['classified' => true, 'items' => [new DetailItem(AdminPages::label('ai_guard.admin.field.zone'), 'kb')]]]);
        yield 'simulator (not classified)' => self::page('simulator', ['page' => $page, 'result' => ['classified' => false, 'items' => []]]);
    }

    /**
     * The appeal queue and one appeal.
     *
     * @return iterable<string, PageFixture>
     */
    private static function appealPages(FormFactoryInterface $forms, AppealPages $pages, StoredDecision $decision, DateTimeImmutable $now): iterable
    {
        $open     = new Appeal(self::ID, 'ABCDEFGH12', AppealStatus::Open, str_repeat('a', 32), '202612', 'k', 'Please <b>look</b> again', $now, self::ID, 'kb', null, 'spoofed_bot', 'acme', 'policy_rule', 'kb#0', 'block', 'person@example.com');
        $resolved = new Appeal(self::ID, 'ABCDEFGH12', AppealStatus::Approved, str_repeat('a', 32), '202612', 'k', '', $now, submissions: 2, resolvedAt: $now, resolvedBy: 'admin', resolutionNote: 'Welcome back', allowEntryId: self::ID, version: 2);
        $filters  = $forms->createNamed('', AppealFilterType::class, [], ['zones' => self::ZONES])->createView();
        yield 'appeals' => self::page('appeals', ['page' => $pages->appeals([$open, $resolved], $filters, false), 'warnings' => [['rule' => 'kb#0', 'approved' => 3, 'resolved' => 5, 'percent' => 60.0]], 'next_cursor' => 'abc', 'query' => []]);
        yield 'appeals (empty, filtered)' => self::page('appeals', ['page' => $pages->appeals([], $filters, true), 'warnings' => [], 'next_cursor' => null, 'query' => []]);
        yield 'appeal (open)' => self::page('appeal', ['page' => $pages->appeal($open, $decision, true, true), 'message' => $open->message, 'dialog' => PolicyPages::DIALOG]);
        yield 'appeal (resolved)' => self::page('appeal', ['page' => $pages->appeal($resolved, null, null, true), 'message' => $resolved->message, 'dialog' => PolicyPages::DIALOG]);
    }

    /**
     * A fixture of an admin template.
     *
     * @param array<string, mixed> $context
     */
    private static function page(string $name, array $context): PageFixture
    {
        return new PageFixture('@NowoAiGuardBundle/admin/' . $name . '.html.twig', $context);
    }

    /**
     * A stored decision.
     */
    private static function decision(DateTimeImmutable $now): StoredDecision
    {
        return new StoredDecision(self::ID, 'ABCDEFGH12', $now, 'kb', null, 'spoofed_bot', 'acme.trainbot', 'acme', 'training', 'high', 'block', 'block', 'policy_rule', 'kb#0', ['HEADLESS_UA'], str_repeat('a', 32), '202612', 'TrainBot/1.0', 'kb_show', null, 'v1');
    }

    /**
     * Form factory, router and translator of a booted test kernel (FormKit types, CSRF on a mock session).
     *
     * @return array{0: FormFactoryInterface, 1: UrlGeneratorInterface, 2: TranslatorInterface}
     */
    private static function services(): array
    {
        $kernel = new TestKernel(['ui' => ['enabled' => true, 'simulator' => true]], ['ui' => true, 'appeals' => true]);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack = $container->get('request_stack');
        assert($stack instanceof RequestStack);
        $stack->push($request);
        $forms      = $container->get('form.factory');
        $urls       = $container->get('router');
        $translator = $container->get('translator');
        assert($forms instanceof FormFactoryInterface);
        assert($urls instanceof UrlGeneratorInterface);
        assert($translator instanceof TranslatorInterface);

        return [$forms, $urls, $translator];
    }
}
