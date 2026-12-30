<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Appeal;

use ArrayObject;
use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealFilter;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Event\AiAppealResolved;
use Nowo\AiGuardBundle\Domain\Event\AiAppealSubmitted;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Event\AiGuardAccessCheckEvent;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Event\AiGuardEvents;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\ExtraFieldExtension;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\AltchaSolver;
use Nowo\AiGuardBundle\Tests\Support\RecordingActionLog;
use PHPUnit\Framework\Attributes\Test;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function array_replace_recursive;
use function base64_encode;
use function html_entity_decode;
use function json_decode;
use function preg_match;
use function range;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function strpos;
use function substr_count;

/**
 * Appeals through a real kernel (0.2 S4): the link of the 403 and challenge pages, the public form (signed link within
 * the retention window, stateless form token, proof of work, rate limits, one open appeal per reference, message cap,
 * optional contact e-mail, no reference oracle), the status page, and the admin review (queue, approve with an allow
 * entry that lets the network through, reject, stale version, spoofed claim, duplicate entry, access checks, audit
 * trail and events).
 */
final class AppealFlowTest extends KernelTestCase
{
    /** Pages on; `viewer` may look, only `admin` may decide. */
    private const UI = ['ui' => ['enabled' => true, 'per_page' => 5], 'security' => ['access_roles' => ['ROLE_USER', 'ROLE_ADMIN'], 'manage_roles' => ['ROLE_ADMIN']]];

    /** The prefix key secret of the test kernel. */
    private const SECRET = 'test-prefix-key-secret-of-32-bytes-or-more';

    /** A network of the crawler's accepted ranges. */
    private const IP = '192.0.2.44';

    /** A training crawler of the shipped catalog: verified from 192.0.2.0/24, blocked in kb. */
    private const TRAIN = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.3; +https://openai.com/gptbot';

    /** @var array<string, string> cookies of the admin session */
    private array $cookies = [];

    #[Test]
    public function aBlockedVisitorAppealsAndAnAdminLetsTheirNetworkThrough(): void
    {
        $this->start(self::UI, ['ui' => true, 'appeals' => true, 'auditkit' => true]);
        /** @var ArrayObject<int, array{string, ?string, bool}> $submitted */
        $submitted = new ArrayObject();
        $resolved  = [];
        $events    = $this->service('event_dispatcher', EventDispatcherInterface::class);
        $events->addListener(AiAppealSubmitted::class, static function (AiAppealSubmitted $event) use ($submitted): void {
            $submitted[] = [$event->reference, $event->zone, $event->merged];
        });
        $events->addListener(AiAppealResolved::class, static function (AiAppealResolved $event) use (&$resolved): void {
            $resolved[] = [$event->status, $event->zone, $event->allowEntryId !== null];
        });

        $blocked = $this->blocked();
        self::assertSame(403, $blocked->getStatusCode());
        [$reference, $link] = self::link((string) $blocked->getContent());
        $json               = json_decode((string) $this->send('GET', '/kb/other', [], self::IP, self::TRAIN, [], ['HTTP_ACCEPT' => 'application/json'])->getContent(), true);
        self::assertIsArray($json);
        self::assertIsString($json['appeal'] ?? null);
        self::assertIsString($json['reference'] ?? null);
        self::assertStringStartsWith('/_ai-guard/appeal/' . $json['reference'] . '?t=', $json['appeal']);

        $form = $this->send('GET', $link);
        self::assertSame(200, $form->getStatusCode());
        self::assertSame('no-store, private', $form->headers->get('Cache-Control'));
        self::assertSame('noindex', $form->headers->get('X-Robots-Tag'));
        self::assertSame('no-referrer', $form->headers->get('Referrer-Policy'));
        $html = (string) $form->getContent();
        self::assertStringContainsString('data-state="form"', $html);
        self::assertStringContainsString('<altcha-widget', $html);
        self::assertStringNotContainsString('ai_guard_appeal[contact]', $html, 'Q-AG2-6: no contact field by default');

        $thanks = $this->post($link, $html, "It is me, a person.\r\n<script>alert(1)</script>\u{202E}");
        self::assertSame(200, $thanks->getStatusCode());
        self::assertStringContainsString('data-testid="ai-guard-appeal-thanks"', (string) $thanks->getContent());
        self::assertSame([[$reference, 'kb', false]], $submitted->getArrayCopy());
        $store  = $this->service(AppealStoreInterface::class, AppealStoreInterface::class);
        $appeal = $store->page(new AppealFilter(), null, 5)->rows[0] ?? null;
        self::assertInstanceOf(Appeal::class, $appeal);
        self::assertSame("It is me, a person.\n<script>alert(1)</script>", $appeal->message);
        self::assertSame('kb', $appeal->zone);
        self::assertSame('verified_bot', $appeal->verdictClass);
        self::assertSame(0, $this->rows('ai_guard_appeal', "ip_prefix_hash LIKE '192.0%' OR allow_key LIKE '192.0%' OR message LIKE '%192.0.2%'"), 'no raw address');

        // a second submission merges into the open appeal
        $again = $this->post($link, (string) $this->send('GET', $link)->getContent(), 'Please look again.');
        self::assertSame(200, $again->getStatusCode());
        self::assertSame(1, $this->rows('ai_guard_appeal'));
        self::assertSame(2, $store->find($appeal->id)?->submissions);
        self::assertSame([[$reference, 'kb', false], [$reference, 'kb', true]], $submitted->getArrayCopy());

        // the status page shows the visitor's own appeal only
        $statusUrl = self::statusUrl((string) $thanks->getContent());
        self::assertStringContainsString('data-status="open"', (string) $this->send('GET', $statusUrl)->getContent());
        self::assertStringContainsString('data-status="none"', (string) $this->send('GET', $statusUrl, [], '203.0.113.9')->getContent());

        // the queue and the appeal page
        $queue = (string) $this->admin('/admin/ai-guard/appeals', 'viewer')->getContent();
        self::assertStringContainsString('data-testid="ai-guard-appeals"', $queue);
        self::assertStringContainsString($reference, $queue);
        self::assertStringContainsString('/admin/ai-guard/appeals', (string) $this->admin('/admin/ai-guard/', 'viewer')->getContent(), 'the appeals tab');
        $page = (string) $this->admin('/admin/ai-guard/appeals/' . $appeal->id, 'viewer')->getContent();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page, 'the message is escaped');
        self::assertStringNotContainsString('<script>alert(1)', $page);
        self::assertStringContainsString('Same network as the decision', $page);
        self::assertStringNotContainsString('data-testid="ai-guard-appeal-approve"', $page, 'viewers do not decide');
        self::assertSame(403, $this->admin('/admin/ai-guard/appeals/' . $appeal->id . '/approve', 'viewer')->getStatusCode());
        $admin = (string) $this->admin('/admin/ai-guard/appeals/' . $appeal->id)->getContent();
        self::assertStringContainsString('data-testid="ai-guard-appeal-approve"', $admin);
        self::assertStringContainsString('data-nowo-ui-dialog-open="ai-guard-policy-dialog"', $admin);

        // approve in the dialog: a stale version is refused, then the allow entry is created
        $path   = '/admin/ai-guard/appeals/' . $appeal->id . '/approve';
        $dialog = $this->send('GET', $path, [], self::IP, 'Mozilla/5.0', [], ['HTTP_X_NOWO_DIALOG' => '1'] + self::basic('admin'));
        self::assertStringContainsString('data-nowo-ui-dialog-actions', (string) $dialog->getContent());
        self::assertTrue(self::allowChecked((string) $dialog->getContent()), 'same network: "allow" starts checked');
        $token = self::token((string) $dialog->getContent(), 'ai_guard_appeal_approve');
        $stale = $this->send('POST', $path, [], self::IP, 'Mozilla/5.0', ['ai_guard_appeal_approve' => ['expected' => '99', 'note' => 'Welcome', 'allow' => '1', 'zone' => 'kb', 'days' => '7', '_token' => $token['_token']]], self::basic('admin'));
        self::assertSame(422, $stale->getStatusCode());
        self::assertStringContainsString('The appeal changed meanwhile', html_entity_decode((string) $stale->getContent()));
        $noNote = $this->send('POST', $path, [], self::IP, 'Mozilla/5.0', ['ai_guard_appeal_approve' => ['expected' => $token['expected'], 'note' => '   ', 'days' => '7', '_token' => $token['_token']]], self::basic('admin'));
        self::assertSame(422, $noNote->getStatusCode());
        self::assertStringContainsString('Write an answer of 1 to 500 characters.', (string) $noNote->getContent());
        $done = $this->send('POST', $path, [], self::IP, 'Mozilla/5.0', ['ai_guard_appeal_approve' => ['expected' => $token['expected'], 'note' => 'Welcome back.', 'allow' => '1', 'zone' => 'kb', 'days' => '7', '_token' => $token['_token']]], ['HTTP_X_NOWO_DIALOG' => '1'] + self::basic('admin'));
        self::assertSame(204, $done->getStatusCode());
        self::assertSame('/admin/ai-guard/appeals/' . $appeal->id, $done->headers->get('X-Nowo-Redirect'));
        $after = $store->find($appeal->id);
        self::assertSame(AppealStatus::Approved, $after?->status);
        self::assertSame('Welcome back.', $after->resolutionNote);
        $entries = $this->service(AllowEntriesStoreInterface::class, AllowEntriesStoreInterface::class)->page(new AllowEntryFilter(), null, 5, $this->clock()->now())->rows;
        self::assertCount(1, $entries);
        self::assertSame(AllowEntrySource::Appeal, $entries[0]->source);
        self::assertSame($appeal->id, $entries[0]->appealId);
        self::assertSame($entries[0]->id, $after->allowEntryId);
        self::assertSame([['approved', 'kb', true]], $resolved);
        $log     = $this->service('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface', RecordingActionLog::class);
        $actions = [];
        foreach ($log->records as $record) {
            $actions[] = $record['action'];
        }
        self::assertContains('ai_guard.appeal.approve', $actions);
        self::assertContains('ai_guard.allow_entry.create', $actions);

        // the network passes once every worker read the snapshot; another network does not
        $this->clock()->sleep(6);
        self::assertSame(200, $this->send('GET', '/kb/page', [], '192.0.2.77', self::TRAIN)->getStatusCode());
        self::assertSame(403, $this->send('GET', '/kb/page', [], '203.0.113.9', self::TRAIN)->getStatusCode(), 'a spoofed claim from elsewhere');
        $status = (string) $this->send('GET', $statusUrl)->getContent();
        self::assertStringContainsString('data-status="approved"', $status);
        self::assertStringContainsString('Welcome back.', $status);
        $closed = $this->send('GET', $path, [], self::IP, 'Mozilla/5.0', [], self::basic('admin'));
        self::assertSame(422, $closed->getStatusCode());
        self::assertStringContainsString('This appeal was already reviewed.', (string) $closed->getContent());
    }

    #[Test]
    public function theLinkIsSignedAndOnlyValidWithinTheRetentionWindow(): void
    {
        $this->start([], ['appeals' => true]);
        [$reference, $link] = self::link((string) $this->blocked()->getContent());
        $forged             = $this->send('GET', sprintf('/_ai-guard/appeal/%s?t=%d.%s', $reference, $this->clock()->now()->getTimestamp(), str_repeat('0', 32)));
        $none               = $this->send('GET', '/_ai-guard/appeal/' . $reference);
        $bad                = $this->send('GET', '/_ai-guard/appeal/UUUUUUUUUU?t=1.x');
        foreach ([$forged, $none, $bad] as $page) {
            self::assertSame(410, $page->getStatusCode());
            self::assertStringContainsString('data-state="invalid_link"', (string) $page->getContent());
        }
        // a reference no decision has: the same form and the same thank-you page (no oracle)
        $keys    = new AppealKeys(self::SECRET);
        $unknown = '0000000000';
        $url     = sprintf('/_ai-guard/appeal/%s?t=%s', $unknown, $keys->linkToken($unknown, $this->clock()->now()->getTimestamp()));
        $thanks  = $this->post($url, (string) $this->send('GET', $url)->getContent(), 'Hello');
        self::assertSame(200, $thanks->getStatusCode());
        self::assertStringContainsString('data-testid="ai-guard-appeal-thanks"', (string) $thanks->getContent());
        self::assertSame(1, $this->rows('ai_guard_appeal', "reference = '0000000000' AND decision_id IS NULL"));
        // lower case and look-alike letters read as the reference
        self::assertSame(200, $this->send('GET', sprintf('/_ai-guard/appeal/%s?t=%s', 'oooooooooo', $keys->linkToken($unknown, $this->clock()->now()->getTimestamp())))->getStatusCode());
        // past decisions_days (30) the link no longer opens the form
        $this->clock()->sleep(31 * 86400);
        self::assertSame(410, $this->send('GET', $link)->getStatusCode());
        // a token from the future (beyond the clock skew) is refused too
        self::assertSame(410, $this->send('GET', sprintf('/_ai-guard/appeal/%s?t=%s', $unknown, $keys->linkToken($unknown, $this->clock()->now()->getTimestamp() + 3600)))->getStatusCode());
    }

    #[Test]
    public function postsNeedTheFormTokenAProofOfWorkAndASameSiteOrigin(): void
    {
        $this->start([], ['appeals' => true]);
        [, $link] = self::link((string) $this->blocked()->getContent());
        $html     = (string) $this->send('GET', $link)->getContent();
        $fields   = self::fields($html);

        $forged = $this->appealPost($link, $fields, ['message' => 'Hi', 'token' => '1.' . str_repeat('a', 32)]);
        self::assertSame(403, $forged->getStatusCode());
        self::assertStringContainsString('data-error="token"', (string) $forged->getContent());
        self::assertSame(403, $this->appealPost($link, $fields, ['message' => 'Hi'], ['HTTP_SEC_FETCH_SITE' => 'cross-site'])->getStatusCode());
        self::assertSame(403, $this->appealPost($link, $fields, ['message' => 'Hi'], ['HTTP_ORIGIN' => 'https://elsewhere.example'])->getStatusCode());
        // another network cannot reuse the token
        self::assertSame(403, $this->send('POST', $link, [], '203.0.113.9', 'Mozilla/5.0', ['ai_guard_appeal' => ['message' => 'Hi'] + $fields, ChallengeContext::FIELD => AltchaSolver::payload()])->getStatusCode());
        $unsolved = $this->appealPost($link, $fields, ['message' => 'Hi'], [], 'not-a-solution');
        self::assertSame(422, $unsolved->getStatusCode());
        self::assertStringContainsString('data-error="solution"', (string) $unsolved->getContent());
        self::assertSame(0, $this->rows('ai_guard_appeal'));
    }

    #[Test]
    public function messagesAreCappedAndTheContactIsOptIn(): void
    {
        $this->start(['appeals' => ['collect_contact' => true, 'message_max' => 100]], ['appeals' => true]);
        [, $link] = self::link((string) $this->blocked()->getContent());
        $html     = (string) $this->send('GET', $link)->getContent();
        self::assertStringContainsString('ai_guard_appeal[contact]', $html);
        self::assertStringContainsString('maxlength="100"', $html);
        $long = $this->post($link, $html, str_repeat('x', 101));
        self::assertSame(422, $long->getStatusCode());
        self::assertStringContainsString('data-error="message"', (string) $long->getContent());
        self::assertStringContainsString(str_repeat('x', 101), (string) $long->getContent(), 'the message is kept for the next try');
        self::assertSame(422, $this->post($link, $html, str_repeat('x', 900))->getStatusCode());
        self::assertSame(422, $this->post($link, $html, " \u{200E}\t ")->getStatusCode());
        $contact = $this->post($link, $html, 'Hi', 'not-an-email');
        self::assertStringContainsString('data-error="contact"', (string) $contact->getContent());
        self::assertSame(200, $this->post($link, $html, 'Hi', ' Ada@Example.ORG ')->getStatusCode());
        $appeal = $this->service(AppealStoreInterface::class, AppealStoreInterface::class)->page(new AppealFilter(), null, 1)->rows[0] ?? null;
        self::assertSame('ada@example.org', $appeal?->contactEmail);
        self::assertSame((new AppealKeys(self::SECRET))->contactHash('ada@example.org'), $appeal->contactHash);
    }

    #[Test]
    public function submissionsAreRateLimitedPerNetworkAndPerReference(): void
    {
        $this->start(['appeals' => ['rate_limit' => ['per_prefix' => 2, 'per_reference' => 3, 'status_per_prefix' => 1]]], ['appeals' => true]);
        [, $link] = self::link((string) $this->blocked()->getContent());
        $html     = (string) $this->send('GET', $link)->getContent();
        self::assertSame(200, $this->post($link, $html, 'One')->getStatusCode());
        self::assertSame(200, $this->post($link, $html, 'Two')->getStatusCode());
        $limited = $this->post($link, $html, 'Three');
        self::assertSame(429, $limited->getStatusCode());
        self::assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
        self::assertStringContainsString('data-state="too_many"', (string) $limited->getContent());
        // the same /24 shares the count; another network may still post, until the reference limit
        self::assertSame(429, $this->post($link, $html, 'Four', null, '192.0.2.99')->getStatusCode());
        $other = (string) $this->send('GET', $link, [], '203.0.113.9')->getContent();
        self::assertSame(200, $this->post($link, $other, 'Five', null, '203.0.113.9')->getStatusCode());
        $third = (string) $this->send('GET', $link, [], '198.51.100.7')->getContent();
        self::assertSame(429, $this->post($link, $third, 'Six', null, '198.51.100.7')->getStatusCode());
        $status = str_replace('?t=', '/status?t=', $link);
        self::assertSame(200, $this->send('GET', $status)->getStatusCode());
        $tooMany = $this->send('GET', $status);
        self::assertSame(429, $tooMany->getStatusCode());
        self::assertNotNull($tooMany->headers->get('Retry-After'));
    }

    #[Test]
    public function junkPostsFromManyNetworksDoNotUseUpTheSiteQuota(): void
    {
        $this->start(['appeals' => ['rate_limit' => ['per_prefix' => 1, 'global' => 2]]], ['appeals' => true]);
        $keys = new AppealKeys(self::SECRET);
        $url  = sprintf('/_ai-guard/appeal/%s?t=%s', 'ABCDEFGHJK', $keys->linkToken('ABCDEFGHJK', $this->clock()->now()->getTimestamp()));
        $html = (string) $this->send('GET', $url, [], '198.51.100.1')->getContent();
        // ZNS-L1: posts without a link token, with a forged form token or without a proof of work, each from a fresh
        // /24, are refused and leave the site quota (2) intact
        foreach (range(1, 6) as $i) {
            $ip = sprintf('10.%d.0.1', $i);
            self::assertSame(410, $this->send('POST', '/_ai-guard/appeal/ABCDEFGHJK', [], $ip, 'Mozilla/5.0', ['ai_guard_appeal' => ['message' => 'junk']])->getStatusCode(), $ip);
            $ip = sprintf('10.%d.1.1', $i);
            self::assertSame(403, $this->send('POST', $url, [], $ip, 'Mozilla/5.0', ['ai_guard_appeal' => ['message' => 'junk', 'token' => 'x'] + self::fields($html), ChallengeContext::FIELD => AltchaSolver::payload()])->getStatusCode(), $ip);
        }
        $other = (string) $this->send('GET', $url, [], '198.51.100.2')->getContent();
        self::assertSame(422, $this->send('POST', $url, [], '198.51.100.2', 'Mozilla/5.0', ['ai_guard_appeal' => ['message' => 'junk'] + self::fields($other), ChallengeContext::FIELD => 'x'], ['HTTP_SEC_FETCH_SITE' => 'same-origin'])->getStatusCode(), 'no proof of work');
        // two real submissions still fit; the third (another reference, another network) hits the site quota
        $first = (string) $this->send('GET', $url, [], '203.0.113.1')->getContent();
        self::assertSame(200, $this->post($url, $first, 'One', null, '203.0.113.1')->getStatusCode());
        $second = (string) $this->send('GET', $url, [], '203.0.114.1')->getContent();
        self::assertSame(200, $this->post($url, $second, 'Two', null, '203.0.114.1')->getStatusCode());
        $next  = sprintf('/_ai-guard/appeal/%s?t=%s', 'BCDEFGHJKM', $keys->linkToken('BCDEFGHJKM', $this->clock()->now()->getTimestamp()));
        $third = (string) $this->send('GET', $next, [], '203.0.115.1')->getContent();
        $full  = $this->post($next, $third, 'Three', null, '203.0.115.1');
        self::assertSame(429, $full->getStatusCode());
        self::assertGreaterThan(0, (int) $full->headers->get('Retry-After'));
    }

    #[Test]
    public function newAppealsAreRefusedWhileTheQueueIsFull(): void
    {
        $this->start(['appeals' => ['max_open' => 1]], ['appeals' => true]);
        $keys = new AppealKeys(self::SECRET);
        $now  = $this->clock()->now()->getTimestamp();
        foreach (['1111111111' => 200, '2222222222' => 503] as $reference => $code) {
            $reference = (string) $reference;
            $url       = sprintf('/_ai-guard/appeal/%s?t=%s', $reference, $keys->linkToken($reference, $now));
            $page      = $this->post($url, (string) $this->send('GET', $url)->getContent(), 'Hello');
            self::assertSame($code, $page->getStatusCode(), $reference);
        }
        self::assertStringContainsString('cannot be received right now', (string) $page->getContent());
        self::assertSame('3600', $page->headers->get('Retry-After'));
    }

    #[Test]
    public function rejectedAndSpoofedAppealsAndTenantChecks(): void
    {
        $this->start(self::UI, ['ui' => true, 'appeals' => true, 'tenants' => true]);
        $decisions = $this->service(DecisionStoreInterface::class, DecisionStoreInterface::class);
        $spoofed   = '019b0000-0000-7000-8000-0000000000a1';
        $tenant    = '019b0000-0000-7000-8000-0000000000a2';
        $decisions->record(new DecisionRecord($spoofed, new DateTimeImmutable('2026-12-17T09:00:00.000000+00:00'), 'kb', null, 'spoofed_bot', 'openai.gptbot', 'openai', 'training', 'high', 'block', 'block', 'zone_rule', 'rule:0', [], str_repeat('a', 32), '202612', str_repeat('b', 64), null, 'kb_show', null, 'v1', true));
        $decisions->record(new DecisionRecord($tenant, new DateTimeImmutable('2026-12-17T09:00:00.000000+00:00'), 'kb', 'org-2', 'declared_bot', 'acme.trainbot', 'acme', 'training', 'high', 'block', 'block', 'zone_rule', 'rule:1', [], str_repeat('a', 32), '202612', str_repeat('b', 64), null, 'kb_show', null, 'v1', true));
        $spoofedRef = (new DecisionId($spoofed))->reference();
        $tenantRef  = (new DecisionId($tenant))->reference();
        $this->appealFor($spoofedRef);
        $this->appealFor($tenantRef, '203.0.113.9');
        $store = $this->service(AppealStoreInterface::class, AppealStoreInterface::class);
        $byRef = [];
        foreach ($store->page(new AppealFilter(), null, 5)->rows as $row) {
            $byRef[$row->reference] = $row;
        }

        // a spoofed claim is never allowed; rejecting it answers the appellant
        $spoofedAppeal = $byRef[$spoofedRef];
        $form          = (string) $this->admin('/admin/ai-guard/appeals/' . $spoofedAppeal->id . '/approve')->getContent();
        self::assertStringContainsString('name="ai_guard_appeal_approve[allow]"', $form);
        self::assertFalse(self::allowChecked($form), 'ZNS-I1: another network than the decision: "allow" starts unchecked');
        $refused = $this->decide($spoofedAppeal, 'approve', ['note' => 'No', 'allow' => '1', 'days' => '5']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('spoofed claim', (string) $refused->getContent());
        $rejected = $this->decide($spoofedAppeal, 'reject', ['note' => "Not a person.\nSorry."]);
        self::assertSame(303, $rejected->getStatusCode());
        self::assertSame(AppealStatus::Rejected, $store->find($spoofedAppeal->id)?->status);

        // per-record tenant checks
        $checks = [];
        $this->service('event_dispatcher', EventDispatcherInterface::class)->addListener(AiGuardEvents::ACCESS_CHECK, static function (AiGuardAccessCheckEvent $event) use (&$checks): void {
            $checks[] = [$event->action, $event->tenant?->value];
            if ($event->tenant?->value === 'org-2' && $event->action === AiGuardAction::DecideAppeal) {
                $event->deny();
            }
        });
        $tenantAppeal = $byRef[$tenantRef];
        self::assertSame(200, $this->admin('/admin/ai-guard/appeals/' . $tenantAppeal->id)->getStatusCode());
        self::assertContains([AiGuardAction::ViewAppeal, 'org-2'], $checks);
        self::assertSame(403, $this->admin('/admin/ai-guard/appeals/' . $tenantAppeal->id . '/reject')->getStatusCode());
        self::assertSame(404, $this->admin('/admin/ai-guard/appeals/019b0000-0000-7000-8000-000000000099')->getStatusCode());

        // filters
        self::assertStringContainsString($tenantRef, (string) $this->admin('/admin/ai-guard/appeals?status=open&tenant=org-2&zone=kb&q=' . $tenantRef)->getContent());
        self::assertStringContainsString('No appeal matches these filters.', (string) $this->admin('/admin/ai-guard/appeals?status=approved')->getContent());
        self::assertStringContainsString('No appeal matches these filters.', (string) $this->admin('/admin/ai-guard/appeals?status=bogus')->getContent());
        self::assertStringContainsString('This is not a decision reference', (string) $this->admin('/admin/ai-guard/appeals?q=nope')->getContent());
        self::assertStringContainsString('This is not a tenant reference', (string) $this->admin('/admin/ai-guard/appeals?tenant=' . str_repeat('x', 200))->getContent());
    }

    #[Test]
    public function aDuplicateAllowEntryIsAFormErrorAndRulesOftenAcceptedAreFlagged(): void
    {
        $this->start(self::UI, ['ui' => true, 'appeals' => true]);
        $keys = new AppealKeys(self::SECRET);
        foreach (['3333333333', '4444444444'] as $reference) {
            $this->appealFor($reference);
        }
        $rows = $this->service(AppealStoreInterface::class, AppealStoreInterface::class)->page(new AppealFilter(), null, 5)->rows;
        self::assertSame(303, $this->decide($rows[0], 'approve', ['note' => 'Ok', 'allow' => '1', 'days' => '5'])->getStatusCode());
        $duplicate = $this->decide($rows[1], 'approve', ['note' => 'Ok', 'allow' => '1', 'days' => '5']);
        self::assertSame(422, $duplicate->getStatusCode());
        self::assertStringContainsString('already exists', (string) $duplicate->getContent());
        $days = $this->decide($rows[1], 'approve', ['note' => 'Ok', 'allow' => '1', 'days' => '400']);
        self::assertStringContainsString('allowed range', (string) $days->getContent());
        self::assertSame(303, $this->decide($rows[1], 'approve', ['note' => 'Ok, no entry'])->getStatusCode());
        $queue = (string) $this->admin('/admin/ai-guard/appeals')->getContent();
        self::assertStringContainsString('data-testid="ai-guard-appeal-warnings"', $queue);
        self::assertSame('0000000000', DecisionReference::normalize('oooooooooo')?->value);
        self::assertNotSame('', $keys->contactHash('a@b.example'));
    }

    /**
     * Boots a kernel with high submission limits (unless given) and empty counters.
     *
     * @param array<string, mixed> $config
     * @param array<string, bool> $features
     */
    private function start(array $config, array $features): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(['appeals' => ['rate_limit' => ['per_prefix' => 100, 'per_reference' => 100]]], $config);
        $this->boot($merged, $features);
        $this->service('cache.app', CacheItemPoolInterface::class)->clear();
    }

    /**
     * The 403 page of the verified training crawler in kb.
     */
    private function blocked(): Response
    {
        $this->storeRanges(['https://openai.com/gptbot.json' => new SourceRanges(new RangeSource('https://openai.com/gptbot.json', 'prefixes_json'), IpRangeSet::fromStrings(['192.0.2.0/24']), new DateTimeImmutable('2026-12-17 10:00:00'), 'h')]);
        $page = $this->send('GET', '/kb/page', [], self::IP, self::TRAIN);
        self::assertSame(403, $page->getStatusCode());

        return $page;
    }

    #[Test]
    public function aFieldTheHostAddsIsInTheFormAndEveryFieldAppearsOnce(): void
    {
        $this->start(['appeals' => ['collect_contact' => true]], ['appeals' => true, 'extra_form_field' => true]);
        [, $link] = self::link((string) $this->blocked()->getContent());
        $html     = (string) $this->send('GET', $link)->getContent();
        $widget   = strpos($html, '<altcha-widget');
        self::assertIsInt($widget);
        foreach (['message', 'contact', 't', 'token', 'host_note'] as $field) {
            $name = 'name="ai_guard_appeal[' . $field . ']"';
            self::assertSame(1, substr_count($html, $name), $field);
            self::assertLessThan($widget, strpos($html, $name), $field . ' comes before the widget');
        }
        self::assertLessThan(strpos($html, 'data-testid="ai-guard-appeal-submit"'), $widget, 'the widget comes before the button');
        self::assertMatchesRegularExpression('~<label[^>]* for="ai_guard_appeal_host_note"[^>]*>Note &lt;b&gt;for us&lt;/b&gt;</label>~', $html, 'the label of the host is escaped');
        self::assertStringNotContainsString(ExtraFieldExtension::LABEL, $html);
        foreach (['ai_guard_appeal_t', 'ai_guard_appeal_token'] as $hidden) {
            self::assertMatchesRegularExpression('~<input type="hidden" id="' . $hidden . '"~', $html);
            self::assertStringNotContainsString('for="' . $hidden . '"', $html, 'a hidden field has no label');
        }
    }

    #[Test]
    public function theChallengePageLinksToTheFormAndOddRequestsAreRefused(): void
    {
        $this->start([], ['appeals' => true, 'challenge' => true]);
        $page = $this->send('GET', '/kb/intro', [], '198.51.100.3', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0');
        self::assertSame(403, $page->getStatusCode());
        self::assertStringContainsString('AIG_003', (string) $page->getContent());
        [, $link] = self::link((string) $page->getContent());
        self::assertSame(200, $this->send('GET', $link, [], '198.51.100.3')->getStatusCode());
        $noNetwork = $this->send('GET', $link, [], '');
        self::assertSame(400, $noNetwork->getStatusCode());
        self::assertSame(410, $this->send('GET', str_replace('?t=', '/status?t=x', $link))->getStatusCode());
    }

    #[Test]
    public function theBuildFailsWithoutWhatAppealsNeed(): void
    {
        foreach ([
            [['allowlist' => ['database' => false]], ['appeals' => true], 'set allowlist.database: true'],
            [[], ['appeals' => true, 'no_altcha' => true], 'appeals.enabled; register Nowo\AltchaTypeBundle'],
            [[], ['appeals' => true, 'no_twig' => true], 'the appeal form needs'],
        ] as [$config, $features, $message]) {
            try {
                $this->boot($config, $features, 'standard', false);
                self::fail('built: ' . $message);
            } catch (Throwable $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    /**
     * Posts the appeal form with the given fields over the rendered ones.
     *
     * @param array<string, string> $fields
     * @param array<string, string> $values
     * @param array<string, string> $server
     */
    private function appealPost(string $link, array $fields, array $values, array $server = [], ?string $solution = null): Response
    {
        return $this->send('POST', $link, [], self::IP, 'Mozilla/5.0', ['ai_guard_appeal' => $values + $fields, ChallengeContext::FIELD => $solution ?? AltchaSolver::payload()], $server);
    }

    /**
     * Opens an appeal for a reference from a network (link token signed by the test).
     */
    private function appealFor(string $reference, string $ip = self::IP): void
    {
        $url  = sprintf('/_ai-guard/appeal/%s?t=%s', $reference, (new AppealKeys(self::SECRET))->linkToken($reference, $this->clock()->now()->getTimestamp()));
        $page = $this->post($url, (string) $this->send('GET', $url, [], $ip)->getContent(), 'Please review.', null, $ip);
        self::assertSame(200, $page->getStatusCode());
    }

    /**
     * Loads the approve or reject form of an appeal as admin and posts it.
     *
     * @param array<string, string> $fields
     */
    private function decide(Appeal $appeal, string $verdict, array $fields): Response
    {
        $path  = '/admin/ai-guard/appeals/' . $appeal->id . '/' . $verdict;
        $name  = 'ai_guard_appeal_' . $verdict;
        $token = self::token((string) $this->admin($path)->getContent(), $name);

        return $this->send('POST', $path, [], self::IP, 'Mozilla/5.0', [$name => $fields + $token], self::basic('admin'));
    }

    /**
     * Posts the appeal form of a page with a fresh proof of work.
     */
    private function post(string $link, string $html, string $message, ?string $contact = null, string $ip = self::IP): Response
    {
        $fields = ['message' => $message] + ($contact === null ? [] : ['contact' => $contact]) + self::fields($html);

        return $this->send('POST', $link, [], $ip, 'Mozilla/5.0', ['ai_guard_appeal' => $fields, ChallengeContext::FIELD => AltchaSolver::payload()], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    /**
     * An admin GET.
     */
    private function admin(string $path, string $user = 'admin'): Response
    {
        return $this->send('GET', $path, [], self::IP, 'Mozilla/5.0', [], self::basic($user));
    }

    /**
     * HTTP basic credentials.
     *
     * @return array<string, string>
     */
    private static function basic(string $user): array
    {
        return ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($user . ':pw')];
    }

    /**
     * The reference and appeal link of a 403 or challenge page.
     *
     * @return array{0: string, 1: string}
     */
    private static function link(string $html): array
    {
        self::assertSame(1, preg_match('#href="(/_ai-guard/appeal/([0-9A-Z]{10})\?t=[^"]+)"#', $html, $match), 'the page links to the appeal form');

        return [$match[2], html_entity_decode($match[1])];
    }

    /**
     * Whether the "allow" checkbox of an approve form is checked.
     */
    private static function allowChecked(string $html): bool
    {
        self::assertSame(1, preg_match('#<input[^>]*name="ai_guard_appeal_approve\[allow\]"[^>]*>#', $html, $match), 'the approve form has the allow checkbox');

        return str_contains($match[0], 'checked');
    }

    /**
     * The status link of a thank-you page ('' when there is none).
     */
    private static function statusUrl(string $html): string
    {
        return preg_match('#href="(/_ai-guard/appeal/[0-9A-Z]{10}/status\?t=[^"]+)"#', $html, $match) === 1 ? html_entity_decode($match[1]) : '';
    }

    /**
     * The hidden `t` and `token` of a rendered appeal form.
     *
     * @return array<string, string>
     */
    private static function fields(string $html): array
    {
        $values = [];
        foreach (['t', 'token'] as $field) {
            if (preg_match(sprintf('/name="ai_guard_appeal\[%s\]"[^>]*value="([^"]*)"/', $field), $html, $match) === 1 || preg_match(sprintf('/value="([^"]*)"[^>]*name="ai_guard_appeal\[%s\]"/', $field), $html, $match) === 1) {
                $values[$field] = html_entity_decode($match[1]);
            }
        }

        return $values;
    }

    /**
     * The `_token` and `expected` of a rendered admin form.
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
     * Sends one request through the kernel, `kernel.terminate` included.
     *
     * @param array<string, string> $cookies
     * @param array<string, mixed> $post
     * @param array<string, string> $server
     */
    private function send(string $method, string $uri, array $cookies = [], string $ip = self::IP, string $userAgent = 'Mozilla/5.0', array $post = [], array $server = []): Response
    {
        self::assertNotNull($this->kernel);
        $request  = Request::create($uri, $method, $post, $cookies + $this->cookies, [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $userAgent] + $server);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }
}
