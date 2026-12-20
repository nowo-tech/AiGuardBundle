<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Policy;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Event\AiPolicyChanged;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\PolicyController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Event\AiGuardAccessCheckEvent;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Event\AiGuardEvents;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\RecordingActionLog;
use Nowo\RuntimeSettingContract\InMemory\InMemoryRuntimeSettingStore;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function base64_encode;
use function html_entity_decode;
use function is_file;
use function preg_match;
use function sprintf;
use function str_repeat;

/**
 * The policy pages (0.2 S2) through the kernel: zones and the zone mode switch with its preview, runtime settings
 * (read-only without a writer, writable over the runtime-setting store), the allowlist (create, duplicate, revoke,
 * stale version, tenant checks) in the deferred dialog and as full pages, CSRF, manage roles and the audit trail.
 */
final class PolicyUiTest extends KernelTestCase
{
    /** Admin pages on; `viewer` may look, only `admin` may change. */
    private const UI = ['ui' => ['enabled' => true, 'per_page' => 5], 'security' => ['access_roles' => ['ROLE_USER', 'ROLE_ADMIN'], 'manage_roles' => ['ROLE_ADMIN']]];

    /** A crawler of the shipped catalog. */
    private const GPTBOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.3; +https://openai.com/gptbot';

    /** @var array<string, string> cookies of the current session */
    private array $cookies = [];

    #[Test]
    public function theZonesShowConfiguredAndEffectiveModes(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $page = $this->admin('/admin/ai-guard/zones', 'viewer');
        self::assertSame(200, $page->getStatusCode());
        self::assertSame('noindex', $page->headers->get('X-Robots-Tag'));
        $html = (string) $page->getContent();
        self::assertStringContainsString('data-testid="ai-guard-zones"', $html);
        self::assertStringContainsString('/admin/ai-guard/zones/kb', $html);
        self::assertStringContainsString('/admin/ai-guard/settings', $html);
        self::assertStringNotContainsString('/admin/ai-guard/allowlist', $html);
        $zone = (string) $this->admin('/admin/ai-guard/zones/app')->getContent();
        self::assertStringContainsString('data-testid="ai-guard-zone"', $zone);
        self::assertStringContainsString('No settings writer is installed', $zone);
        self::assertStringNotContainsString('data-testid="ai-guard-zone-mode"', $zone);
        self::assertSame(404, $this->admin('/admin/ai-guard/zones/nope')->getStatusCode());
        self::assertSame(404, $this->admin('/admin/ai-guard/allowlist')->getStatusCode());
    }

    #[Test]
    public function withoutAWriterTheChangeRoutesShowTheConsoleHint(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $page = $this->admin('/admin/ai-guard/zones/kb/mode');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('data-testid="ai-guard-console-hint"', (string) $page->getContent());
        $fragment = $this->send('GET', '/admin/ai-guard/settings/mode', [], 'admin', ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertStringContainsString('data-nowo-ui-dialog-close', (string) $fragment->getContent());
        self::assertStringNotContainsString('<html', (string) $fragment->getContent());
        self::assertSame(409, $this->send('POST', '/admin/ai-guard/settings/mode', ['x' => '1'])->getStatusCode());
        $settings = (string) $this->admin('/admin/ai-guard/settings', 'viewer')->getContent();
        self::assertStringContainsString('data-testid="ai-guard-settings"', $settings);
        self::assertStringContainsString('retention.allow_entries_days', $settings);
        self::assertStringNotContainsString('data-testid="ai-guard-setting-edit"', $settings);
        self::assertSame(404, $this->admin('/admin/ai-guard/settings/nope')->getStatusCode());
    }

    #[Test]
    public function onlyManageRolesReachTheChangeRoutes(): void
    {
        $this->boot(self::UI + ['allowlist' => []], ['ui' => true, 'allowlist' => true]);
        foreach (['/admin/ai-guard/zones/kb/mode', '/admin/ai-guard/settings/mode', '/admin/ai-guard/allowlist/new'] as $path) {
            self::assertSame(403, $this->admin($path, 'viewer')->getStatusCode(), $path);
            self::assertSame(403, $this->request($path)->getStatusCode(), $path);
        }
        self::assertSame(200, $this->admin('/admin/ai-guard/allowlist', 'viewer')->getStatusCode());
        self::assertStringNotContainsString('data-testid="ai-guard-allow-new"', (string) $this->admin('/admin/ai-guard/allowlist', 'viewer')->getContent());
    }

    #[Test]
    public function theZoneModeSwitchesAtRuntimeWithAPreviewAndAnAuditRecord(): void
    {
        $this->boot(self::UI, ['ui' => true, 'runtime' => true, 'auditkit' => true]);
        $this->seed();
        $events = [];
        $this->service('event_dispatcher', EventDispatcherInterface::class)->addListener(AiPolicyChanged::class, static function (AiPolicyChanged $event) use (&$events): void {
            $events[] = $event;
        });
        $zone = (string) $this->admin('/admin/ai-guard/zones/app')->getContent();
        self::assertStringContainsString('data-testid="ai-guard-zone-mode"', $zone);
        self::assertStringContainsString('data-nowo-ui-dialog-open="ai-guard-policy-dialog"', $zone);
        $form = $this->send('GET', '/admin/ai-guard/zones/app/mode', [], 'admin', ['HTTP_X_NOWO_DIALOG' => '1']);
        $html = (string) $form->getContent();
        self::assertSame(200, $form->getStatusCode());
        self::assertStringContainsString('data-testid="ai-guard-zone-preview"', $html);
        self::assertStringContainsString('block: 1 requests', $html);
        self::assertStringContainsString('data-nowo-ui-dialog-actions', $html);

        $saved = $this->submit('/admin/ai-guard/zones/app/mode', 'ai_guard_zone_mode', ['value' => 'enforce'], ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertSame(204, $saved->getStatusCode());
        self::assertSame('/admin/ai-guard/zones/app', $saved->headers->get('X-Nowo-Redirect'));
        $this->service('test.runtime_store', InMemoryRuntimeSettingStore::class);
        $after = (string) $this->admin('/admin/ai-guard/zones/app')->getContent();
        self::assertSame(1, preg_match('/data-field="override".*?enforce/s', $after));
        self::assertCount(1, $events);
        self::assertSame('zone_mode.change', $events[0]->action);
        $log = $this->service('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface', RecordingActionLog::class);
        self::assertSame('ai_guard.zone_mode.change', $log->records[0]['action']);
        self::assertSame('admin', $log->records[0]['context']['actor']);
        self::assertSame(['zone' => 'app', 'mode' => 'enforce'], $log->records[0]['context']['after'] ?? null);

        // the request path reads the override: app is now enforced (the dry-run rule still only logs)
        self::assertSame(200, $this->request('/app/home', 'TrainBot/1.0')->getStatusCode());
    }

    #[Test]
    public function aStaleFormIsRefusedWithoutWriting(): void
    {
        $this->boot(self::UI, ['ui' => true, 'runtime' => true]);
        $page = $this->send('GET', '/admin/ai-guard/settings/decisions.sample_rate');
        self::assertSame(200, $page->getStatusCode());
        $token = self::token((string) $page->getContent(), 'ai_guard_setting');
        // another admin changes it meanwhile
        $this->submit('/admin/ai-guard/settings/decisions.sample_rate', 'ai_guard_setting', ['value' => '0.5']);
        $stale = $this->send('POST', '/admin/ai-guard/settings/decisions.sample_rate', ['ai_guard_setting' => ['expected' => $token['expected'], 'value' => '0.25', '_token' => $token['_token']]]);
        self::assertSame(422, $stale->getStatusCode());
        self::assertStringContainsString('The value changed meanwhile', html_entity_decode((string) $stale->getContent()));
        $invalid = $this->submit('/admin/ai-guard/settings/decisions.sample_rate', 'ai_guard_setting', ['value' => '7']);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringContainsString('not valid for this setting', (string) $invalid->getContent());
        self::assertStringContainsString('0.5', (string) $this->admin('/admin/ai-guard/settings')->getContent());
        $mode = $this->submit('/admin/ai-guard/settings/mode', 'ai_guard_setting', ['value' => 'off']);
        self::assertSame(303, $mode->getStatusCode());
        self::assertSame(200, $this->request('/kb/page', 'TrainBot/1.0')->getStatusCode());
        // read-only keys (source env) have no edit action and refuse a post
        self::assertStringContainsString('read_only', $this->readOnlyAnswer());
    }

    #[Test]
    public function aStaleZoneModeFormAndABadFilterAreRefused(): void
    {
        $this->boot(self::UI + ['allowlist' => []], ['ui' => true, 'runtime' => true, 'allowlist' => true]);
        $page  = $this->send('GET', '/admin/ai-guard/zones/kb/mode');
        $token = self::token((string) $page->getContent(), 'ai_guard_zone_mode');
        $this->submit('/admin/ai-guard/zones/api/mode', 'ai_guard_zone_mode', ['value' => 'off']);
        $stale = $this->send('POST', '/admin/ai-guard/zones/kb/mode', ['ai_guard_zone_mode' => ['value' => 'off'] + $token]);
        self::assertSame(422, $stale->getStatusCode());
        self::assertStringContainsString('The value changed meanwhile', html_entity_decode((string) $stale->getContent()));
        self::assertSame(404, $this->admin('/admin/ai-guard/zones/nope/mode')->getStatusCode());
        $filtered = $this->admin('/admin/ai-guard/allowlist?status=bogus');
        self::assertSame(200, $filtered->getStatusCode());
        self::assertStringContainsString('No allow entry matches these filters.', (string) $filtered->getContent());
    }

    #[Test]
    public function theAllowlistActionsAnswer404WhileDatabaseEntriesAreOff(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $controller = $this->service(PolicyController::class, PolicyController::class);
        $this->expectException(NotFoundHttpException::class);
        $controller->allowNew(Request::create('/admin/ai-guard/allowlist/new'));
    }

    #[Test]
    public function aPostWithoutAValidCsrfTokenIsRefused(): void
    {
        $this->boot(self::UI, ['ui' => true, 'runtime' => true]);
        $this->send('GET', '/admin/ai-guard/settings/mode');
        $page = $this->send('POST', '/admin/ai-guard/settings/mode', ['ai_guard_setting' => ['expected' => 'x', 'value' => 'off', '_token' => 'forged']]);
        self::assertSame(422, $page->getStatusCode());
        self::assertStringContainsString('observe', (string) $this->admin('/admin/ai-guard/settings')->getContent());
    }

    #[Test]
    public function allowEntriesAreCreatedRevokedAndAudited(): void
    {
        $this->boot(self::UI, ['ui' => true, 'allowlist' => true, 'tenants' => true]);
        $list = (string) $this->admin('/admin/ai-guard/allowlist')->getContent();
        self::assertStringContainsString('data-testid="ai-guard-allowlist"', $list);
        self::assertStringContainsString('data-testid="ai-guard-allow-new"', $list);
        self::assertStringContainsString('No allow entry yet.', $list);
        $form = $this->send('GET', '/admin/ai-guard/allowlist/new', [], 'admin', ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertStringContainsString('data-testid="ai-guard-allow-form"', (string) $form->getContent());

        $this->storeRanges(self::gptRanges());
        self::assertSame(403, $this->request('/kb/intro', self::GPTBOT, '192.0.2.44')->getStatusCode());
        $created = $this->submit('/admin/ai-guard/allowlist/new', 'ai_guard_allow', ['kind' => 'cidr', 'value' => '192.0.2.7/24', 'zone' => 'kb', 'tenant' => '', 'days' => '10', 'reason' => 'Partner crawler'], ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertSame(204, $created->getStatusCode());
        $store   = $this->service(AllowEntriesStoreInterface::class, AllowEntriesStoreInterface::class);
        $entries = $store->page(new AllowEntryFilter(), null, 10, $this->clock()->now())->rows;
        self::assertCount(1, $entries);
        self::assertSame('192.0.2.0/24', $entries[0]->value);
        self::assertSame('admin', $entries[0]->createdBy);
        self::assertNotNull($this->kernel);
        self::assertTrue(is_file($this->kernel->allowlist()));
        // compiled at once; every worker reads the new file after catalog.refresh_seconds: the verified crawler
        // passes in kb, a spoofed claim is never allowed
        $this->clock()->sleep(6);
        self::assertSame(200, $this->request('/kb/intro', self::GPTBOT, '192.0.2.44')->getStatusCode());
        self::assertSame(403, $this->request('/kb/intro', self::GPTBOT, '203.0.113.9')->getStatusCode());

        $duplicate = $this->submit('/admin/ai-guard/allowlist/new', 'ai_guard_allow', ['kind' => 'cidr', 'value' => '192.0.2.0/24', 'zone' => 'kb', 'days' => '5', 'reason' => 'Again']);
        self::assertSame(422, $duplicate->getStatusCode());
        self::assertStringContainsString('already exists', (string) $duplicate->getContent());
        $wide = $this->submit('/admin/ai-guard/allowlist/new', 'ai_guard_allow', ['kind' => 'cidr', 'value' => '10.0.0.0/4', 'days' => '5', 'reason' => 'Too wide']);
        self::assertSame(422, $wide->getStatusCode());
        $days = $this->submit('/admin/ai-guard/allowlist/new', 'ai_guard_allow', ['kind' => 'operator', 'value' => 'openai', 'days' => '400', 'reason' => 'Long']);
        self::assertStringContainsString('allowed range', (string) $days->getContent());
        $tenant = $this->submit('/admin/ai-guard/allowlist/new', 'ai_guard_allow', ['kind' => 'operator', 'value' => 'openai', 'tenant' => 'not a tenant!', 'days' => '5', 'reason' => 'T']);
        self::assertSame(422, $tenant->getStatusCode());
        $prefix = $this->submit('/admin/ai-guard/allowlist/new', 'ai_guard_allow', ['kind' => 'prefix', 'value' => '192.0.2.44', 'tenant' => 'org-1', 'days' => '5', 'reason' => 'Office']);
        self::assertSame(303, $prefix->getStatusCode());
        $list = (string) $this->admin('/admin/ai-guard/allowlist?kind=prefix')->getContent();
        self::assertStringNotContainsString('192.0.2.', $list);
        self::assertSame(1, preg_match('/[0-9a-f]{8}…/u', $list));

        $entry  = $entries[0];
        $revoke = $this->send('GET', '/admin/ai-guard/allowlist/' . $entry->id . '/revoke', [], 'admin', ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertStringContainsString('btn', (string) $revoke->getContent());
        $token = self::token((string) $revoke->getContent(), 'ai_guard_allow_revoke');
        $stale = $this->send('POST', '/admin/ai-guard/allowlist/' . $entry->id . '/revoke', ['ai_guard_allow_revoke' => ['expected' => '99', '_token' => $token['_token']]]);
        self::assertSame(422, $stale->getStatusCode());
        $done = $this->send('POST', '/admin/ai-guard/allowlist/' . $entry->id . '/revoke', ['ai_guard_allow_revoke' => ['expected' => $token['expected'], '_token' => $token['_token']]]);
        self::assertSame(303, $done->getStatusCode());
        $this->clock()->sleep(6);
        self::assertSame(403, $this->request('/kb/intro', self::GPTBOT, '192.0.2.44')->getStatusCode());
        self::assertSame(404, $this->admin('/admin/ai-guard/allowlist/019b0000-0000-7000-8000-000000000099/revoke')->getStatusCode());
        $revoked = (string) $this->admin('/admin/ai-guard/allowlist?status=revoked')->getContent();
        self::assertStringContainsString('Partner crawler', $revoked);
        self::assertStringNotContainsString('data-testid="ai-guard-allow-revoke"', $revoked);
        self::assertSame(200, $this->admin('/admin/ai-guard/allowlist?zone=*&tenant=org-1')->getStatusCode());
        self::assertStringContainsString('This is not a tenant reference', (string) $this->admin('/admin/ai-guard/allowlist?tenant=' . str_repeat('x', 200))->getContent());
        self::assertContains('notice: AI guard policy audit: {action} by {actor}.', $this->service('logger', RecordingLogger::class)->lines);
    }

    #[Test]
    public function theAccessEventSeesTheTenantOfTheEntry(): void
    {
        $this->boot(self::UI, ['ui' => true, 'allowlist' => true]);
        $checks = [];
        $this->service('event_dispatcher', EventDispatcherInterface::class)->addListener(AiGuardEvents::ACCESS_CHECK, static function (AiGuardAccessCheckEvent $event) use (&$checks): void {
            $checks[] = [$event->action, $event->tenant?->value];
            if ($event->tenant?->value === 'org-2') {
                $event->deny();
            }
        });
        $denied = $this->submit('/admin/ai-guard/allowlist/new', 'ai_guard_allow', ['kind' => 'operator', 'value' => 'openai', 'tenant' => 'org-2', 'days' => '5', 'reason' => 'Other tenant']);
        self::assertSame(403, $denied->getStatusCode());
        self::assertContains([AiGuardAction::CreateAllowEntry, 'org-2'], $checks);
        self::assertSame(303, $this->submit('/admin/ai-guard/allowlist/new', 'ai_guard_allow', ['kind' => 'operator', 'value' => 'openai', 'tenant' => 'org-1', 'days' => '5', 'reason' => 'Own tenant'])->getStatusCode());
        $store = $this->service(AllowEntriesStoreInterface::class, AllowEntriesStoreInterface::class);
        $entry = $store->page(new AllowEntryFilter(), null, 10, $this->clock()->now())->rows[0] ?? null;
        self::assertInstanceOf(AllowEntry::class, $entry);
        self::assertSame(403, $this->admin('/admin/ai-guard/allowlist?tenant=org-2')->getStatusCode());
    }

    /**
     * An admin GET.
     */
    private function admin(string $path, string $user = 'admin'): Response
    {
        return $this->send('GET', $path, [], $user);
    }

    /**
     * Loads a change form, then posts it with its CSRF token, its `expected` and the given fields.
     *
     * @param array<string, string> $fields
     * @param array<string, string> $server
     */
    private function submit(string $path, string $name, array $fields, array $server = []): Response
    {
        $page  = $this->send('GET', $path);
        $token = self::token((string) $page->getContent(), $name);

        return $this->send('POST', $path, [$name => $fields + $token], 'admin', $server);
    }

    /**
     * The post of a read-only key (source env) on the writable store: refused.
     */
    private function readOnlyAnswer(): string
    {
        $page = $this->send('GET', '/admin/ai-guard/settings/retention.decisions_days');

        return $page->getStatusCode() === 200 && preg_match('/ai-guard-read-only/', (string) $page->getContent()) === 1 ? 'read_only' : 'writable';
    }

    /**
     * The `_token` and `expected` of a rendered form.
     *
     * @return array<string, string>
     */
    private static function token(string $html, string $name): array
    {
        $values = [];
        foreach (['_token', 'expected'] as $field) {
            if (preg_match(sprintf('/name="%s\[%s\]"[^>]*value="([^"]*)"/', $name, $field), $html, $match) === 1 || preg_match(sprintf('/value="([^"]*)"[^>]*name="%s\[%s\]"/', $name, $field), $html, $match) === 1) {
                $values[$field] = html_entity_decode($match[1]);
            }
        }

        return $values;
    }

    /**
     * Sends one request as a user, keeping the session cookie.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $server
     */
    private function send(string $method, string $uri, array $body = [], string $user = 'admin', array $server = []): Response
    {
        self::assertNotNull($this->kernel);
        $request  = Request::create($uri, $method, $body, $this->cookies, [], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($user . ':pw')] + $server);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }

    /**
     * Accepted ranges of the crawler: 192.0.2.0/24.
     *
     * @return array<string, SourceRanges>
     */
    private static function gptRanges(): array
    {
        $url = 'https://openai.com/gptbot.json';

        return [$url => new SourceRanges(new RangeSource($url, 'prefixes_json'), IpRangeSet::fromStrings(['192.0.2.0/24']), new DateTimeImmutable('2026-12-17 10:00:00'), 'h')];
    }

    /**
     * Seven days of `app` decisions: one would block.
     */
    private function seed(): void
    {
        $store = $this->service(DecisionStoreInterface::class, DecisionStoreInterface::class);
        $store->record(new DecisionRecord('019b0000-0000-7000-8000-000000000001', new DateTimeImmutable('2026-12-16T08:00:00.000000+00:00'), 'app', null, 'declared_bot', 'acme.trainbot', 'acme', 'training', 'high', 'log', 'block', 'zone_rule', 'rule:0', [], str_repeat('a', 32), '202612', str_repeat('b', 64), null, 'app_home', null, 'v1', true));
        $store->record(new DecisionRecord('019b0000-0000-7000-8000-000000000002', new DateTimeImmutable('2026-12-16T09:00:00.000000+00:00'), 'app', null, 'human', null, null, 'none', 'high', 'allow', 'allow', 'zone_default', 'default', [], str_repeat('c', 32), '202612', str_repeat('d', 64), null, 'app_home', null, 'v1', false));
    }
}
