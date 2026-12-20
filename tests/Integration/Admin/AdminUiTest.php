<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Admin;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Event\AiGuardAccessCheckEvent;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Event\AiGuardEvents;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function base64_encode;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function str_repeat;
use function strtolower;
use function strtr;

/**
 * The read-only admin pages (0.2 S1) through the kernel: access (roles, role hierarchy, the access event with the
 * tenant, demo mode), overview, decision list (filters, search by reference, keyset pager), decision page (no full
 * hash, User-Agent excerpt only for bot classes), catalog status, and the build-time requirements.
 */
final class AdminUiTest extends KernelTestCase
{
    /** Admin pages on. */
    private const UI = ['ui' => ['enabled' => true, 'per_page' => 5]];

    #[Test]
    public function theOverviewSumsTheAggregatesOfSevenAndThirtyDays(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $this->seed();
        $page = $this->admin('/admin/ai-guard/');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        self::assertSame('noindex', $page->headers->get('X-Robots-Tag'));
        $html = (string) $page->getContent();
        self::assertStringContainsString('data-testid="ai-guard-overview"', $html);
        self::assertStringContainsString('Classified requests (7 days)', $html);
        self::assertStringContainsString('10 in 30 days', $html);
        self::assertStringContainsString('data-testid="ai-guard-breakdown"', $html);
        self::assertStringContainsString('data-testid="ai-guard-operators"', $html);
        self::assertStringContainsString('/admin/ai-guard/decisions?operator=acme', $html);
        self::assertStringContainsString('/admin/ai-guard/catalog', $html);
    }

    #[Test]
    public function anEmptyOverviewSaysSo(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        self::assertStringContainsString('No traffic recorded yet.', (string) $this->admin('/admin/ai-guard/')->getContent());
    }

    #[Test]
    public function theDecisionListPagesByCursorNewestFirst(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $ids  = $this->seed();
        $html = (string) $this->admin('/admin/ai-guard/decisions')->getContent();
        self::assertStringContainsString('data-testid="ai-guard-decisions"', $html);
        self::assertStringContainsString((new DecisionId($ids[6]))->reference(), $html);
        self::assertStringNotContainsString((new DecisionId($ids[0]))->reference(), $html);
        self::assertSame(1, preg_match('/href="[^"]*cursor=([A-Za-z0-9_-]+)[^"]*"/', $html, $match));
        $older = (string) $this->admin('/admin/ai-guard/decisions?cursor=' . $match[1])->getContent();
        self::assertStringContainsString((new DecisionId($ids[0]))->reference(), $older);
        self::assertStringNotContainsString((new DecisionId($ids[6]))->reference(), $older);
        $tampered = (string) $this->admin('/admin/ai-guard/decisions?cursor=not-a-cursor')->getContent();
        self::assertStringContainsString((new DecisionId($ids[6]))->reference(), $tampered);
    }

    #[Test]
    public function theReferenceSearchNormalisesWhatAPersonTypes(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $ids       = $this->seed();
        $reference = (new DecisionId($ids[3]))->reference();
        $typed     = strtolower(strtr($reference, ['1' => 'L', '0' => 'o']));
        $html      = (string) $this->admin('/admin/ai-guard/decisions?q=' . $typed)->getContent();
        self::assertStringContainsString($reference, $html);
        self::assertStringNotContainsString((new DecisionId($ids[4]))->reference(), $html);

        $invalid = (string) $this->admin('/admin/ai-guard/decisions?q=nope')->getContent();
        self::assertStringContainsString('This is not a decision reference', $invalid);
        self::assertStringContainsString('No decision matches these filters.', $invalid);
        $tenant = (string) $this->admin('/admin/ai-guard/decisions?tenant=' . str_repeat('x', 129))->getContent();
        self::assertStringContainsString('This is not a tenant reference.', $tenant);
        $choice = (string) $this->admin('/admin/ai-guard/decisions?zone=nowhere')->getContent();
        self::assertStringContainsString('No decision matches these filters.', $choice);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function filters(): iterable
    {
        yield 'zone' => ['zone=api', 1];
        yield 'class' => ['class=spoofed_bot', 4];
        yield 'operator' => ['operator=acme', 5];
        yield 'action' => ['action=log', 2];
        yield 'would' => ['would=log', 1];
        yield 'tenant' => ['tenant=org-1', 1];
        yield 'from + to' => ['from=2026-12-01&to=2026-12-01', 1];
    }

    #[Test]
    #[DataProvider('filters')]
    public function theListFiltersAreExact(string $query, int $rows): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $this->seed();
        $html = (string) $this->admin('/admin/ai-guard/decisions?' . $query)->getContent();
        self::assertSame($rows, preg_match_all('#/admin/ai-guard/decisions/[0-9a-f-]{36}"#', $html), $query);
    }

    #[Test]
    public function theDecisionPageShowsCodesButNoFullHash(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $ids  = $this->seed();
        $page = $this->admin('/admin/ai-guard/decisions/' . $ids[6]);
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getContent();
        self::assertStringContainsString((new DecisionId($ids[6]))->reference(), $html);
        self::assertStringContainsString('abcdef01…', $html);
        self::assertStringNotContainsString('abcdef0123', $html);
        self::assertStringNotContainsString(str_repeat('b', 64), $html);
        self::assertStringContainsString('Bot/1.0', $html);
        self::assertStringContainsString('UA_TOKEN:acme.bot', $html);

        $human = (string) $this->admin('/admin/ai-guard/decisions/' . $ids[1])->getContent();
        self::assertStringNotContainsString('Bot/1.0', $human);
        self::assertSame(404, $this->admin('/admin/ai-guard/decisions/00000000-0000-7000-8000-000000000000')->getStatusCode());
    }

    #[Test]
    public function theCatalogPageListsEverySource(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $html = (string) $this->admin('/admin/ai-guard/catalog')->getContent();
        self::assertStringContainsString('data-testid="ai-guard-catalog"', $html);
        self::assertStringContainsString('openai.com', $html);
        self::assertStringContainsString('data-testid="ai-guard-source-state"', $html);
        self::assertStringContainsString('degraded', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'overview' => ['/admin/ai-guard/'];
        yield 'decisions' => ['/admin/ai-guard/decisions'];
        yield 'catalog' => ['/admin/ai-guard/catalog'];
    }

    #[Test]
    #[DataProvider('pages')]
    public function onlyAccessRolesOpenThePages(string $path): void
    {
        $this->boot(self::UI, ['ui' => true]);
        self::assertSame(403, $this->admin($path, 'viewer')->getStatusCode());
        self::assertSame(403, $this->request($path)->getStatusCode());
        self::assertSame(200, $this->admin($path)->getStatusCode());
    }

    #[Test]
    public function theAccessEventSeesTheTenantOfTheRecordAndDecides(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $ids    = $this->seed();
        $events = [];
        $this->service('event_dispatcher', EventDispatcherInterface::class)->addListener(AiGuardEvents::ACCESS_CHECK, static function (AiGuardAccessCheckEvent $event) use (&$events): void {
            $events[] = $event;
            if ($event->tenant?->value === 'org-1') {
                $event->deny();
            }
            if ($event->actor?->id === 'viewer') {
                $event->grant();
            }
        });
        self::assertSame(403, $this->admin('/admin/ai-guard/decisions/' . $ids[5])->getStatusCode());
        $last = $events[1] ?? null;
        self::assertInstanceOf(AiGuardAccessCheckEvent::class, $last);
        self::assertSame(AiGuardAction::ViewDecision, $last->action);
        self::assertSame($ids[5], $last->recordId);
        self::assertSame('admin', $last->actor?->id);
        self::assertContains('ROLE_ADMIN', $last->actor->roles ?? []);
        self::assertSame(200, $this->admin('/admin/ai-guard/decisions/' . $ids[4], 'viewer')->getStatusCode());
        self::assertSame(403, $this->admin('/admin/ai-guard/decisions?tenant=org-1')->getStatusCode());
    }

    #[Test]
    public function demosMayOpenThePagesWithoutSecurity(): void
    {
        $this->boot(['ui' => ['enabled' => true], 'security' => ['access_checker' => 'allow_all', 'allow_unauthenticated' => true]], ['ui' => true, 'no_security' => true]);
        self::assertSame(200, $this->request('/admin/ai-guard/')->getStatusCode());
        $this->boot(['ui' => ['enabled' => true], 'security' => ['allow_unauthenticated' => true]], ['ui' => true, 'no_security' => true]);
        self::assertSame(403, $this->request('/admin/ai-guard/')->getStatusCode());
    }

    #[Test]
    public function aDecisionStoreOfNoneListsNothing(): void
    {
        $this->boot(self::UI + ['decisions' => ['store' => 'none']], ['ui' => true], schema: false);
        self::assertStringContainsString('No decision stored yet.', (string) $this->admin('/admin/ai-guard/decisions')->getContent());
        self::assertSame(404, $this->admin('/admin/ai-guard/decisions/00000000-0000-7000-8000-000000000000')->getStatusCode());
        self::assertStringContainsString('No traffic recorded yet.', (string) $this->admin('/admin/ai-guard/')->getContent());
        [$code, $display] = $this->command('nowo:ai-guard:decisions:backfill-reference');
        self::assertSame(0, $code);
        self::assertStringContainsString('Filled the reference of 0 decisions; 0 left', $display);
    }

    #[Test]
    public function withThePagesOffNoRouteIsRegistered(): void
    {
        $this->boot([], ['ui' => true]);
        self::assertSame(404, $this->admin('/admin/ai-guard/')->getStatusCode());
    }

    #[Test]
    public function theHostLayoutAndPrefixAreConfigurable(): void
    {
        $this->boot(['ui' => ['enabled' => true, 'path_prefix' => '/ops/bots', 'layout' => '@NowoUiKit/layout/admin.html.twig']], ['ui' => true]);
        self::assertSame(200, $this->admin('/ops/bots/catalog')->getStatusCode());
        self::assertSame('/ops/bots', $this->container()->getParameter('nowo_ai_guard.ui.path_prefix'));
        $this->boot(self::UI, ['ui' => true, 'form_profile' => true]);
        self::assertStringContainsString('Any zone', (string) $this->admin('/admin/ai-guard/decisions')->getContent());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, bool>, string}>
     */
    public static function invalidSetups(): iterable
    {
        yield 'no UiKit' => [self::UI, ['ui' => true, 'no_ui_kit' => true], 'NowoUiKitBundle'];
        yield 'no SecurityBundle' => [self::UI, ['ui' => true, 'no_security' => true], 'SecurityBundle'];
        yield 'no CSRF' => [self::UI, ['ui' => true, 'no_csrf' => true], 'symfony/security-csrf'];
        yield 'allow_all alone' => [['ui' => ['enabled' => true], 'security' => ['access_checker' => 'allow_all']], ['ui' => true], 'allow_unauthenticated: true'];
        yield 'trailing slash' => [['ui' => ['enabled' => true, 'path_prefix' => '/admin/']], ['ui' => true], 'no trailing slash'];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, bool> $features
     */
    #[Test]
    #[DataProvider('invalidSetups')]
    public function anIncompleteSetupFailsTheBuild(array $config, array $features, string $message): void
    {
        try {
            $this->boot($config, $features, schema: false);
            self::fail('The build should fail.');
        } catch (Throwable $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertTrue($error instanceof InvalidArgumentException || $error instanceof InvalidConfigurationException, $error::class);
        }
    }

    #[Test]
    public function theBackfillFillsTheReferenceOfOldRowsOnce(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $ids = $this->seed();
        $this->connection()->executeStatement('UPDATE nowo_ai_guard_decision SET reference = NULL');
        $this->connection()->executeStatement('UPDATE nowo_ai_guard_decision SET id = ? WHERE id = ?', ['zzzzzzzz-not-a-uuid', $ids[2]]);
        [$code, $display] = $this->command('nowo:ai-guard:decisions:backfill-reference', ['--chunk' => '2']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Filled the reference of 6 decisions; 1 left without one.', $display);
        self::assertSame((new DecisionId($ids[6]))->reference(), $this->connection()->fetchOne('SELECT reference FROM nowo_ai_guard_decision WHERE id = ?', [$ids[6]]));
        [, $again] = $this->command('nowo:ai-guard:decisions:backfill-reference');
        self::assertStringContainsString('Filled the reference of 0 decisions; 1 left without one.', $again);
        [$invalid] = $this->command('nowo:ai-guard:decisions:backfill-reference', ['--chunk' => 'many']);
        self::assertSame(2, $invalid);
    }

    /**
     * A request as a signed-in user (HTTP basic, password `pw`).
     */
    private function admin(string $path, string $user = 'admin'): Response
    {
        return $this->request($path, 'Mozilla/5.0', '192.0.2.10', ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($user . ':pw')]);
    }

    /**
     * Seven decisions (oldest first) and their aggregates: five on 2026-12-17 in `kb`, one on 2026-12-01 in `api`
     * (30-day window only), one human allow in `app`, plus three more aggregate hits.
     *
     * @return list<string> ids, oldest first
     */
    private function seed(): array
    {
        $store = $this->service(DecisionStoreInterface::class, DecisionStoreInterface::class);
        $rows  = [
            ['2026-12-01T09:00:00', 'api', null, 'spoofed_bot', 'acme', 'block', 'block'],
            ['2026-12-17T08:00:00', 'app', null, 'unknown', null, 'log', 'block'],
            ['2026-12-17T08:10:00', 'kb', null, 'declared_bot', 'acme', 'log', 'log'],
            ['2026-12-17T08:20:00', 'kb', null, 'spoofed_bot', 'acme', 'block', 'block'],
            ['2026-12-17T08:30:00', 'kb', null, 'verified_bot', 'acme', 'allow', 'allow'],
            ['2026-12-17T08:40:00', 'kb', 'org-1', 'spoofed_bot', 'other', 'block', 'block'],
            ['2026-12-17T08:50:00', 'kb', null, 'spoofed_bot', 'acme', 'block', 'block'],
        ];
        $ids = [];
        foreach ($rows as $i => [$at, $zone, $tenant, $class, $operator, $action, $would]) {
            $id    = sprintf('019b0000-0000-7000-8000-%012d', $i + 1);
            $ids[] = $id;
            $store->record(new DecisionRecord($id, new DateTimeImmutable($at . '.000000+00:00'), $zone, $tenant, $class, $operator === null ? null : $operator . '.bot', $operator, 'training', 'high', $action, $would, 'zone_rule', 'rule:0', ['UA_TOKEN:acme.bot'], 'abcdef0123456789abcdef0123456789', '202612', str_repeat('b', 64), 'Bot/1.0', 'kb_show', null, 'v1', true));
        }
        for ($i = 0; $i < 3; ++$i) {
            $store->record(new DecisionRecord(sprintf('019b0000-0000-7000-9000-%012d', $i), new DateTimeImmutable('2026-12-16T10:00:00.000000+00:00'), 'kb', null, 'verified_bot', 'acme.bot', 'acme', 'search', 'high', 'allow', 'allow', 'allowlist', 'allowlist', [], str_repeat('c', 32), '202612', str_repeat('d', 64), null, null, null, 'v1', false));
        }

        return $ids;
    }
}
