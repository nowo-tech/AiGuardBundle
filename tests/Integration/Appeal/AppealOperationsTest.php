<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Appeal;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Application\Appeal\AppealReviewer;
use Nowo\AiGuardBundle\Application\Appeal\AppealSubmitter;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataSubject;
use Nowo\AiGuardBundle\Domain\Port\AiGuardPersonalDataInterface;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;

use function gc_collect_cycles;
use function json_decode;
use function json_encode;
use function memory_get_usage;
use function sprintf;
use function str_contains;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * Appeals outside the pages (0.2 S4): the retention purge (open appeals closed as expired with the message and the
 * contact cleared, old resolved ones deleted), the personal data operations by contact e-mail and by tenant (port and
 * console command), and worker mode: one booted kernel takes appeals of two networks and an approval with nothing
 * kept between requests.
 */
final class AppealOperationsTest extends KernelTestCase
{
    #[Test]
    public function thePurgeExpiresOpenAppealsAndDeletesOldOnes(): void
    {
        $this->boot([], ['appeals' => true]);
        $submitter = $this->service(AppealSubmitter::class, AppealSubmitter::class);
        $store     = $this->service(AppealStoreInterface::class, AppealStoreInterface::class);
        $old       = $submitter->submit(self::ref('1111111111'), 'Old one', null, '192.0.2.1');
        $resolved  = $submitter->submit(self::ref('2222222222'), 'Resolved', null, '192.0.2.1');
        $this->service(AppealReviewer::class, AppealReviewer::class)->reject($resolved, $resolved->version, 'No', new ActorRef('admin'));
        $this->clock()->sleep(91 * 86400);
        $fresh        = $submitter->submit(self::ref('3333333333'), 'Fresh', null, '192.0.2.1');
        [$code, $out] = $this->command('nowo:ai-guard:purge');
        self::assertSame(0, $code);
        self::assertStringContainsString('1 appeals; closed 1 unanswered appeals', $out);
        $expired = $store->find($old->id);
        self::assertSame(AppealStatus::Expired, $expired?->status);
        self::assertSame('', $expired->message);
        self::assertSame('system:expired', $expired->resolvedBy);
        self::assertNull($store->find($resolved->id));
        self::assertSame(AppealStatus::Open, $store->find($fresh->id)?->status);
        // a new appeal for the expired reference opens again
        self::assertNotSame($old->id, $submitter->submit(self::ref('1111111111'), 'Again', null, '192.0.2.1')->id);
    }

    #[Test]
    public function personalDataIsCountedExportedAndErasedByContactOrTenant(): void
    {
        $this->boot(['appeals' => ['collect_contact' => true]], ['appeals' => true]);
        $decisions = $this->service(DecisionStoreInterface::class, DecisionStoreInterface::class);
        $id        = '019b0000-0000-7000-8000-0000000000b1';
        $decisions->record(new DecisionRecord($id, new DateTimeImmutable('2026-12-17T09:00:00.000000+00:00'), 'kb', 'org-1', 'verified_bot', 'openai.gptbot', 'openai', 'training', 'high', 'block', 'block', 'zone_rule', 'rule:1', [], str_repeat('a', 32), '202612', str_repeat('b', 64), null, 'kb_show', null, 'v1', true));
        $submitter = $this->service(AppealSubmitter::class, AppealSubmitter::class);
        $tenant    = $submitter->submit(self::ref((new DecisionId($id))->reference()), 'Mine', 'ada@example.org', '192.0.2.1');
        $submitter->submit(self::ref('4444444444'), "Two\nlines", 'Ada@Example.org', '198.51.100.1');
        $submitter->submit(self::ref('5555555555'), 'Someone else', 'bob@example.org', '198.51.100.1');
        $this->service(AppealReviewer::class, AppealReviewer::class)->approve($tenant, $tenant->version, 'Ok', true, 'kb', 5, new ActorRef('admin'));
        $port = $this->service(AiGuardPersonalDataInterface::class, AiGuardPersonalDataInterface::class);
        self::assertSame(['appeals' => 2], $port->count(PersonalDataSubject::contact('ada@example.org'))->counts);

        [$code, $out] = $this->command('nowo:ai-guard:personal-data', ['operation' => 'export', '--contact' => ' ADA@example.org']);
        self::assertSame(0, $code);
        /** @var array{counts: array<string, int>, records: list<array<string, mixed>>} $export */
        $export = json_decode($out, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame(['appeals' => 2], $export['counts']);
        self::assertSame("Two\nlines", $export['records'][1]['message'] ?? null);
        self::assertSame('Ok', $export['records'][0]['reply'] ?? null);
        [$code, $out] = $this->command('nowo:ai-guard:personal-data', ['operation' => 'count', '--tenant' => 'org-1']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Found 4 rows.', $out, 'appeal, allow entry, decision, aggregate');
        [$code, $out] = $this->command('nowo:ai-guard:personal-data', ['operation' => 'erase', '--contact' => 'ada@example.org']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Erased 3 rows.', $out, 'two appeals, one allow entry detached');
        self::assertSame(1, $this->rows('ai_guard_appeal'));
        self::assertSame(1, $this->rows('ai_guard_allow_entry', 'appeal_id IS NULL'));
        [, $out] = $this->command('nowo:ai-guard:personal-data', ['operation' => 'erase', '--tenant' => 'org-1']);
        self::assertStringContainsString('Erased 3 rows.', $out);
        self::assertSame(0, $this->rows('ai_guard_decision'));
        self::assertSame(0, $this->rows('ai_guard_allow_entry'));
        self::assertSame(['appeals' => 0, 'allow_entries' => 0, 'decisions' => 0, 'aggregates' => 0], $port->count(PersonalDataSubject::tenant(new TenantRef('org-1')))->counts);

        foreach ([
            ['operation' => 'show', '--contact' => 'a@b.example'],
            ['operation' => 'count'],
            ['operation' => 'count', '--contact' => 'a@b.example', '--tenant' => 'org-1'],
            ['operation' => 'count', '--contact' => 'not an e-mail'],
            ['operation' => 'count', '--tenant' => 'not a tenant!'],
        ] as $input) {
            self::assertSame(2, $this->command('nowo:ai-guard:personal-data', $input)[0], sprintf('%s', json_encode($input)));
        }
    }

    #[Test]
    public function oneBootedKernelTakesAppealsOfTwoNetworksWithNothingKept(): void
    {
        $this->boot(['appeals' => ['rate_limit' => ['status_per_prefix' => 10000]]], ['appeals' => true, 'no_debug' => true]);
        $kernel = $this->kernel;
        self::assertNotNull($kernel);
        $submitter = $this->service(AppealSubmitter::class, AppealSubmitter::class);
        $first     = $submitter->submit(self::ref('6666666666'), 'First network', null, '192.0.2.10');
        $submitter->submit(self::ref('7777777777'), 'Second network', null, '198.51.100.10');
        $keys     = new AppealKeys('test-prefix-key-secret-of-32-bytes-or-more');
        $baseline = 0;
        for ($i = 0; $i < 600; ++$i) {
            if ($i === 100) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
            if ($i === 300) {
                $this->service(AppealReviewer::class, AppealReviewer::class)->reject($first, $first->version, 'Answered', new ActorRef('admin'));
            }
            $own      = $i % 2 === 0;
            $ip       = $own ? '192.0.2.' . (10 + $i % 50) : '198.51.100.10';
            $request  = Request::create(sprintf('/_ai-guard/appeal/6666666666/status?t=%s', $keys->linkToken('6666666666', $this->clock()->now()->getTimestamp())), 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
            $response = $kernel->handle($request);
            $expected = $own ? ($i >= 300 ? 'rejected' : 'open') : 'none';
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('data-status="' . $expected . '"', (string) $response->getContent(), sprintf('iteration %d', $i));
            self::assertSame($own && $i >= 300, str_contains((string) $response->getContent(), 'Answered'));
            $kernel->terminate($request, $response);
        }
        gc_collect_cycles();
        self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $baseline);
        self::assertNull($submitter->statusOf(self::ref('7777777777'), 'not-an-ip'));
    }

    /**
     * A reference.
     */
    private static function ref(string $value): DecisionReference
    {
        $reference = DecisionReference::normalize($value);
        self::assertInstanceOf(DecisionReference::class, $reference);

        return $reference;
    }
}
