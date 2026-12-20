<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryStatus;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealException;
use Nowo\AiGuardBundle\Domain\Appeal\AppealFilter;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataSubject;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotFile;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotWriter;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalAllowEntriesStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalAppealStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalCatalogStateStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionReader;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalPersonalData;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Tests\Support\SequenceIds;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Process\Process;

use function array_map;
use function array_unique;
use function array_values;
use function dirname;
use function getmypid;
use function glob;
use function ksort;
use function sort;
use function sprintf;
use function str_repeat;
use function sys_get_temp_dir;
use function trim;

use const PHP_BINARY;

/**
 * The DBAL stores on the test database (SQLite locally; MySQL 8.4, MariaDB 11.4 and PostgreSQL 17 in CI): idempotent
 * decision rows, atomic aggregate upserts under concurrent writers (REQ-RUNTIME-003), chunked purges, the sync
 * history, and the mapping (XML = attributes, prefix, exact collations).
 */
final class DbalStoresTest extends TestCase
{
    private Connection $connection;

    private DbalDecisionStore $decisions;

    protected function setUp(): void
    {
        [$this->connection] = TestDatabase::fresh();
        $this->decisions    = new DbalDecisionStore($this->connection, new TableNames(), TestDatabase::writer($this->connection));
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    #[Test]
    public function decisionsAreStoredOnceAndCountedOnce(): void
    {
        $this->decisions->record($this->record('00000000-0000-7000-8000-000000000001', true));
        $this->decisions->record($this->record('00000000-0000-7000-8000-000000000001', true));
        $this->decisions->record($this->record('00000000-0000-7000-8000-000000000002', false));
        $this->decisions->record($this->record('00000000-0000-7000-8000-000000000003', false, 'allow'));
        self::assertSame(1, TestDatabase::number($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_ai_guard_decision')));
        $row = $this->connection->fetchAssociative('SELECT * FROM nowo_ai_guard_decision');
        self::assertIsArray($row);
        self::assertSame('["UA_TOKEN:acme.bot"]', $row['evidence']);
        self::assertNull($row['tenant_ref']);
        $stats = $this->decisions->dailyStats('2026-12-17', '2026-12-17');
        self::assertCount(2, $stats);
        self::assertSame('allow', $stats[0]['action']);
        self::assertSame(1, TestDatabase::number($stats[0]['hits']));
        self::assertSame(2, TestDatabase::number($stats[1]['hits']));
        self::assertSame('', $stats[1]['tenant_ref']);
    }

    #[Test]
    public function theAdminReaderPagesSearchesAndSumsOnEveryPlatform(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->decisions->record($this->record(sprintf('00000000-0000-7000-8000-%012d', $i), true, $i === 5 ? 'log' : 'block', sprintf('2026-12-17T10:00:0%d.000000+00:00', $i % 3)));
        }
        $reader = new DbalDecisionReader($this->connection, new TableNames());
        $first  = $reader->page(new DecisionFilter(), null, 2);
        self::assertCount(2, $first->rows);
        self::assertNotNull($first->next);
        $seen = [];
        for ($page = $first;; $page = $reader->page(new DecisionFilter(), $page->next, 2)) {
            foreach ($page->rows as $row) {
                $seen[] = $row->id;
            }
            if (!$page->next instanceof DecisionCursor) {
                break;
            }
        }
        self::assertCount(5, $seen);
        self::assertSame($seen, array_values(array_unique($seen)));
        $id        = new DecisionId('00000000-0000-7000-8000-000000000003');
        $reference = DecisionReference::of($id);
        $found     = $reader->page(new DecisionFilter(tenant: null, from: new DateTimeImmutable('2026-12-17'), to: new DateTimeImmutable('2026-12-18'), reference: $reference), null, 10);
        self::assertSame([$id->value], array_map(static fn (StoredDecision $row): string => $row->id, $found->rows));
        self::assertSame($reference->value, $reader->find($id->value)?->reference);
        self::assertSame(['UA_TOKEN:acme.bot'], $reader->find($id->value)->evidence);
        self::assertNull($reader->find('00000000-0000-7000-8000-000000000099'));
        self::assertCount(1, $reader->page(new DecisionFilter(zone: 'kb', verdictClass: 'spoofed_bot', operatorId: 'acme', action: 'log', wouldAction: 'log'), null, 10)->rows);
        $sums = $reader->aggregates('2026-12-17', '2026-12-17');
        self::assertCount(2, $sums);
        self::assertSame(5, $sums[0]->hits + $sums[1]->hits);

        $this->connection->executeStatement('UPDATE nowo_ai_guard_decision SET reference = NULL');
        self::assertSame(5, $this->decisions->missingReferences());
        $after = $this->decisions->backfillReferences(3);
        self::assertSame('00000000-0000-7000-8000-000000000003', $after);
        self::assertSame('00000000-0000-7000-8000-000000000005', $this->decisions->backfillReferences(3, $after));
        self::assertNull($this->decisions->backfillReferences(3, '00000000-0000-7000-8000-000000000005'));
        self::assertSame(0, $this->decisions->missingReferences());
    }

    #[Test]
    public function purgesDeleteInChunks(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->decisions->record($this->record(sprintf('00000000-0000-7000-8000-%012d', $i), true, 'block', sprintf('2026-11-%02dT10:00:00.000000+00:00', $i)));
        }
        $this->decisions->record($this->record('00000000-0000-7000-8000-000000000009', true));
        self::assertSame(5, $this->decisions->purgeDecisions(new DateTimeImmutable('2026-12-01'), 2));
        self::assertSame(0, $this->decisions->purgeDecisions(new DateTimeImmutable('2026-12-01'), 2));
        self::assertSame(1, TestDatabase::number($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_ai_guard_decision')));
        self::assertSame(5, $this->decisions->purgeAggregates(new DateTimeImmutable('2026-12-01')));
        self::assertCount(1, $this->decisions->dailyStats('2026-01-01', '2026-12-31'));
    }

    #[Test]
    public function syncHistoryKeepsTheNewestRowsPerSource(): void
    {
        $states = new DbalCatalogStateStore($this->connection, new TableNames(), TestDatabase::writer($this->connection), new SequenceIds());
        $states->record([]);
        for ($day = 1; $day <= 4; ++$day) {
            $at = new DateTimeImmutable(sprintf('2026-12-%02d 03:00:00', $day));
            $states->record([
                new CatalogState('https://a', '0.1.0', $at, CatalogState::OK, 'hash' . $day, $day),
                new CatalogState('https://b', '0.1.0', $at, $day === 4 ? CatalogState::FAILED : CatalogState::UNCHANGED, null, 0, $day === 4 ? 'RANGES_EMPTY' : null),
            ]);
        }
        $latest = $states->latest();
        self::assertSame(4, $latest['https://a']->prefixCount);
        self::assertSame('hash4', $latest['https://a']->contentHash);
        self::assertSame('RANGES_EMPTY', $latest['https://b']->errorCode);
        self::assertSame('2026-12-04 03:00:00', $latest['https://b']->checkedAt->format('Y-m-d H:i:s'));
        self::assertSame(4, $states->trim(2));
        self::assertSame(0, $states->trim(2));
        self::assertSame(4, TestDatabase::number($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_ai_guard_catalog_state')));
        $this->connection->executeStatement("UPDATE nowo_ai_guard_catalog_state SET checked_at = '2026-12-09 00:00:00', status = 'odd' WHERE source_url = 'https://a' AND prefix_count = 3");
        self::assertSame('odd', $states->latest()['https://a']->status);
        if (TestDatabase::family($this->connection) === 'sqlite') {
            $this->connection->executeStatement("UPDATE nowo_ai_guard_catalog_state SET checked_at = 'garbage' WHERE source_url = 'https://b'");
            self::assertArrayNotHasKey('https://b', $states->latest(), 'unreadable rows are skipped');
        }
    }

    #[Test]
    public function concurrentWritersNeverLoseACount(): void
    {
        $processes = [];
        for ($worker = 1; $worker <= 4; ++$worker) {
            $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/record.php', (string) $worker, '50', '5'], null, ['NOWO_TEST_DATABASE_URL' => TestDatabase::isServer() ? TestDatabase::url() : ''], null, 120);
            $process->start();
            $processes[] = $process;
        }
        foreach ($processes as $process) {
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertStringContainsString('done', $process->getOutput());
        }
        self::assertSame(200, TestDatabase::number($this->connection->fetchOne('SELECT SUM(hits) FROM nowo_ai_guard_daily_stat')));
        self::assertSame(1, TestDatabase::number($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_ai_guard_daily_stat')));
        self::assertSame(40, TestDatabase::number($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_ai_guard_decision')));
    }

    #[Test]
    public function allowEntriesAreUniquePerKeyVersionedAndPurged(): void
    {
        $store = new DbalAllowEntriesStore($this->connection, new TableNames(), TestDatabase::writer($this->connection));
        $now   = new DateTimeImmutable('2026-12-17 10:00:00', new DateTimeZone('UTC'));
        $entry = static fn (string $id, string $value, ?string $zone, ?string $tenant, string $created, string $expires, AllowEntryKind $kind = AllowEntryKind::Cidr): AllowEntry => new AllowEntry($id, $kind, $value, $zone, $tenant, 'Reason ' . $id, AllowEntrySource::Manual, null, 'admin', new DateTimeImmutable($created, new DateTimeZone('UTC')), new DateTimeImmutable($expires, new DateTimeZone('UTC')));
        $store->create($entry('00000000-0000-7000-8000-000000000001', '192.0.2.0/24', 'kb', null, '2026-12-17 09:00:00', '2026-12-20 00:00:00'), $now);
        try {
            $store->create($entry('00000000-0000-7000-8000-000000000002', '192.0.2.0/24', 'kb', null, '2026-12-17 09:30:00', '2026-12-21 00:00:00'), $now);
            self::fail('duplicate expected');
        } catch (AllowEntryException $exception) {
            self::assertSame('duplicate', $exception->reason);
        }
        $store->create($entry('00000000-0000-7000-8000-000000000003', '192.0.2.0/24', 'api', 'org-1', '2026-12-17 09:40:00', '2026-12-17 09:50:00'), $now->modify('-1 hour'));
        // the api entry expired at 09:50: the same key may be created again
        $store->create($entry('00000000-0000-7000-8000-000000000004', '192.0.2.0/24', 'api', 'org-1', '2026-12-17 09:55:00', '2026-12-24 00:00:00'), $now);
        $store->create($entry('00000000-0000-7000-8000-000000000005', 'acme', null, null, '2026-12-17 09:58:00', '2026-12-24 00:00:00', AllowEntryKind::Operator), $now);
        $found = $store->find('00000000-0000-7000-8000-000000000004');
        self::assertInstanceOf(AllowEntry::class, $found);
        self::assertSame('org-1', $found->tenant);
        self::assertSame('2026-12-24 00:00:00', $found->expiresAt->format('Y-m-d H:i:s'));
        self::assertNull($store->find('00000000-0000-7000-8000-000000000099'));
        self::assertCount(3, $store->active($now));

        $page = $store->page(new AllowEntryFilter(), null, 2, $now);
        self::assertSame(['00000000-0000-7000-8000-000000000005', '00000000-0000-7000-8000-000000000004'], array_map(static fn (AllowEntry $e): string => $e->id, $page->rows));
        self::assertInstanceOf(DecisionCursor::class, $page->next);
        $older = $store->page(new AllowEntryFilter(), $page->next, 2, $now);
        self::assertSame(['00000000-0000-7000-8000-000000000003', '00000000-0000-7000-8000-000000000001'], array_map(static fn (AllowEntry $e): string => $e->id, $older->rows));
        self::assertNull($older->next);
        self::assertCount(1, $store->page(new AllowEntryFilter(AllowEntryStatus::Expired), null, 10, $now)->rows);
        self::assertCount(3, $store->page(new AllowEntryFilter(AllowEntryStatus::Active), null, 10, $now)->rows);
        self::assertCount(1, $store->page(new AllowEntryFilter(kind: AllowEntryKind::Operator), null, 10, $now)->rows);
        self::assertCount(1, $store->page(new AllowEntryFilter(zone: AllowEntryFilter::ALL_ZONES), null, 10, $now)->rows);
        self::assertCount(2, $store->page(new AllowEntryFilter(zone: 'api'), null, 10, $now)->rows);
        self::assertCount(2, $store->page(new AllowEntryFilter(tenant: new TenantRef('org-1')), null, 10, $now)->rows);

        try {
            $store->revoke('00000000-0000-7000-8000-000000000001', 7, 'admin', $now);
            self::fail('stale expected');
        } catch (AllowEntryException $exception) {
            self::assertSame('stale', $exception->reason);
        }
        $revoked = $store->revoke('00000000-0000-7000-8000-000000000001', 1, 'other', $now);
        self::assertSame(2, $revoked->version);
        self::assertSame('other', $revoked->revokedBy);
        self::assertSame(AllowEntryStatus::Revoked, $revoked->status($now));
        self::assertCount(1, $store->page(new AllowEntryFilter(AllowEntryStatus::Revoked), null, 10, $now)->rows);
        try {
            $store->revoke('00000000-0000-7000-8000-000000000001', 2, 'other', $now);
            self::fail('stale expected');
        } catch (AllowEntryException $exception) {
            self::assertSame('stale', $exception->reason);
        }
        try {
            $store->revoke('00000000-0000-7000-8000-000000000099', 1, 'other', $now);
            self::fail('not found expected');
        } catch (AllowEntryException $exception) {
            self::assertSame('not_found', $exception->reason);
        }
        // a revoked entry frees its key at once
        $store->create($entry('00000000-0000-7000-8000-000000000006', '192.0.2.0/24', 'kb', null, '2026-12-17 10:00:00', '2026-12-18 00:00:00'), $now);
        $this->connection->insert('nowo_ai_guard_allow_entry', ['id' => '00000000-0000-7000-8000-000000000007', 'kind' => 'nope', 'value' => 'v', 'reason' => 'r', 'source' => 'manual', 'created_by' => 'x', 'created_at' => '2026-12-17 10:00:00', 'expires_at' => '2026-12-18 00:00:00', 'version' => 1]);
        self::assertNull($store->find('00000000-0000-7000-8000-000000000007'), 'unreadable rows are skipped');
        self::assertCount(3, $store->active($now));
        self::assertCount(5, $store->page(new AllowEntryFilter(), null, 10, $now)->rows);

        self::assertSame(2, $store->purge(new DateTimeImmutable('2026-12-17 10:00:01', new DateTimeZone('UTC'))));
        self::assertSame(0, $store->purge(new DateTimeImmutable('2026-12-17 10:00:01', new DateTimeZone('UTC'))));
    }

    #[Test]
    public function concurrentCreatesKeepOneActiveEntryAndCompilesAlwaysLeaveAReadableSnapshot(): void
    {
        $env       = ['NOWO_TEST_DATABASE_URL' => TestDatabase::isServer() ? TestDatabase::url() : ''];
        $script    = dirname(__DIR__, 2) . '/Fixtures/bin/allow.php';
        $processes = [];
        for ($worker = 1; $worker <= 4; ++$worker) {
            $process = new Process([PHP_BINARY, $script, 'create', (string) $worker], null, $env, null, 120);
            $process->start();
            $processes[] = $process;
        }
        $outputs = [];
        foreach ($processes as $process) {
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            $outputs[] = trim($process->getOutput());
        }
        sort($outputs);
        self::assertSame(['created', 'duplicate', 'duplicate', 'duplicate'], $outputs);
        self::assertSame(1, TestDatabase::number($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_ai_guard_allow_entry')));

        $file      = sys_get_temp_dir() . '/nowo-ai-guard-race-' . getmypid() . '/allowlist.json';
        $processes = [];
        for ($worker = 1; $worker <= 4; ++$worker) {
            $process = new Process([PHP_BINARY, $script, 'compile', (string) $worker, '10', $file], null, $env, null, 120);
            $process->start();
            $processes[] = $process;
        }
        foreach ($processes as $process) {
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertStringContainsString('done', $process->getOutput());
        }
        // the last compile saw every entry: the snapshot holds all 41
        $snapshot = new AllowSnapshotFile($file);
        (new AllowSnapshotWriter(new DbalAllowEntriesStore($this->connection, new TableNames(), TestDatabase::writer($this->connection)), $snapshot, new MockClock('2026-12-17 10:00:00', 'UTC')))->compile();
        self::assertCount(41, $snapshot->load()->entries);
        self::assertSame([], glob(dirname($file) . '/*.tmp') ?: [], 'no temporary file is left');
    }

    #[Test]
    public function appealsMergePerReferenceResolveOnceAndArePurged(): void
    {
        $store  = new DbalAppealStore($this->connection, new TableNames(), TestDatabase::writer($this->connection));
        $at     = static fn (string $time): DateTimeImmutable => new DateTimeImmutable($time, new DateTimeZone('UTC'));
        $appeal = static fn (string $id, string $reference, string $created, ?string $contact = null): Appeal => new Appeal($id, $reference, AppealStatus::Open, str_repeat('a', 32), '202612', str_repeat('c', 64), 'Message ' . $id, $at($created), contactEmail: $contact, contactHash: $contact === null ? null : str_repeat('e', 64));
        $first  = $store->submit($appeal('00000000-0000-7000-8000-000000000001', 'AAAAAAAAAA', '2026-12-17 09:00:00', 'ada@example.org'));
        self::assertSame(1, $first->submissions);
        $merged = $store->submit($appeal('00000000-0000-7000-8000-000000000002', 'AAAAAAAAAA', '2026-12-17 09:05:00'));
        self::assertSame($first->id, $merged->id);
        self::assertSame(2, $merged->submissions);
        self::assertSame('Message 00000000-0000-7000-8000-000000000001', $merged->message, 'the first message is kept');
        $store->submit($appeal('00000000-0000-7000-8000-000000000003', 'BBBBBBBBBB', '2026-12-17 09:10:00'));
        $store->submit($appeal('00000000-0000-7000-8000-000000000004', 'CCCCCCCCCC', '2026-12-17 09:20:00'));
        self::assertSame(3, $store->countOpen());

        $this->decisions->record($this->record('00000000-0000-7000-8000-0000000000d1', true));
        $decision = (new DbalDecisionReader($this->connection, new TableNames()))->find('00000000-0000-7000-8000-0000000000d1');
        self::assertInstanceOf(StoredDecision::class, $decision);
        $store->attachDecision($first->id, $decision);
        $attached = $store->find($first->id);
        self::assertSame('00000000-0000-7000-8000-0000000000d1', $attached?->decisionId);
        self::assertSame('kb', $attached->zone);
        self::assertSame('rule:0', $attached->ruleRef);
        self::assertTrue($attached->hasDecision());
        self::assertTrue($decision->sameNetwork($attached->ipPrefixHash, $attached->keyEpoch));
        self::assertNull($decision->sameNetwork($attached->ipPrefixHash, '202601'));

        $page = $store->page(new AppealFilter(), null, 2);
        self::assertSame(['00000000-0000-7000-8000-000000000004', '00000000-0000-7000-8000-000000000003'], array_map(static fn (Appeal $a): string => $a->id, $page->rows));
        self::assertInstanceOf(DecisionCursor::class, $page->next);
        self::assertCount(1, $store->page(new AppealFilter(), $page->next, 2)->rows);
        self::assertCount(1, $store->page(new AppealFilter(AppealStatus::Open, 'kb', null, DecisionReference::normalize('AAAAAAAAAA')), null, 10)->rows);
        self::assertCount(0, $store->page(new AppealFilter(tenant: new TenantRef('org-1')), null, 10)->rows);
        self::assertSame($first->id, $store->latestFor('AAAAAAAAAA', str_repeat('c', 64))?->id);
        self::assertNull($store->latestFor('AAAAAAAAAA', str_repeat('d', 64)));

        $now      = $at('2026-12-17 10:00:00');
        $resolved = $store->resolve($first->id, 1, AppealStatus::Approved, 'admin', 'Ok', '00000000-0000-7000-8000-0000000000e1', $now);
        self::assertSame(AppealStatus::Approved, $resolved->status);
        self::assertSame(2, $resolved->version);
        self::assertSame('00000000-0000-7000-8000-0000000000e1', $resolved->allowEntryId);
        self::assertSame('2026-12-17 10:00:00', $resolved->resolvedAt?->format('Y-m-d H:i:s'));
        foreach ([[$first->id, 2, 'not_open'], ['00000000-0000-7000-8000-000000000003', 7, 'stale'], ['00000000-0000-7000-8000-000000000099', 1, 'not_found']] as [$id, $version, $reason]) {
            try {
                $store->resolve($id, $version, AppealStatus::Rejected, 'admin', 'No', null, $now);
                self::fail($reason . ' expected');
            } catch (AppealException $exception) {
                self::assertSame($reason, $exception->reason);
            }
        }
        $store->resolve('00000000-0000-7000-8000-000000000003', 1, AppealStatus::Rejected, 'admin', 'No', null, $now);
        // the reference may be appealed again once its appeal is resolved
        self::assertNotSame($first->id, $store->submit($appeal('00000000-0000-7000-8000-000000000005', 'AAAAAAAAAA', '2026-12-17 10:00:00'))->id);
        $acceptance = $store->acceptance($at('2026-12-10 00:00:00'));
        self::assertCount(2, $acceptance);
        $byRule = [];
        foreach ($acceptance as $rule) {
            $byRule[$rule->ruleRef ?? ''] = [$rule->resolved, $rule->approved];
        }
        ksort($byRule);
        self::assertSame(['' => [1, 0], 'rule:0' => [1, 1]], $byRule);
        self::assertSame([], $store->acceptance($at('2026-12-18 00:00:00')));

        $this->connection->insert('nowo_ai_guard_appeal', ['id' => '00000000-0000-7000-8000-000000000009', 'reference' => 'ZZZZZZZZZZ', 'status' => 'nope', 'ip_prefix_hash' => 'h', 'key_epoch' => '202612', 'allow_key' => str_repeat('f', 64), 'message' => 'm', 'submissions' => 1, 'created_at' => '2026-12-17 10:00:00', 'version' => 1]);
        self::assertNull($store->find('00000000-0000-7000-8000-000000000009'), 'unreadable rows are skipped');
        self::assertCount(4, $store->page(new AppealFilter(), null, 10)->rows);

        // 90 days later: CCCCCCCCCC (open, 09:20) expires, the appeals resolved at 10:00 stay until a later run
        $purged = $store->purge($at('2026-12-17 09:59:00'), $at('2027-03-17 10:00:00'));
        self::assertSame(['expired' => 1, 'deleted' => 0], $purged);
        $expired = $store->find('00000000-0000-7000-8000-000000000004');
        self::assertSame(AppealStatus::Expired, $expired?->status);
        self::assertSame('', $expired->message);
        self::assertSame(['expired' => 1, 'deleted' => 3], $store->purge($at('2027-03-18 00:00:00'), $at('2027-03-18 00:00:00')));
        self::assertSame(0, $store->countOpen());
    }

    #[Test]
    public function concurrentSubmissionsKeepOneOpenAppealPerReference(): void
    {
        $env       = ['NOWO_TEST_DATABASE_URL' => TestDatabase::isServer() ? TestDatabase::url() : ''];
        $script    = dirname(__DIR__, 2) . '/Fixtures/bin/appeal.php';
        $processes = [];
        for ($worker = 1; $worker <= 4; ++$worker) {
            $process = new Process([PHP_BINARY, $script, (string) $worker], null, $env, null, 120);
            $process->start();
            $processes[] = $process;
        }
        $ids = [];
        foreach ($processes as $process) {
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            $ids[] = trim($process->getOutput());
        }
        self::assertCount(1, array_unique($ids), 'every worker merged into the same appeal');
        self::assertSame(1, TestDatabase::number($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_ai_guard_appeal')));
        self::assertSame(4, TestDatabase::number($this->connection->fetchOne('SELECT submissions FROM nowo_ai_guard_appeal')));
    }

    #[Test]
    public function personalDataIsErasedInChunksByContactAndTenant(): void
    {
        $writer = TestDatabase::writer($this->connection);
        $keys   = new AppealKeys('test-prefix-key-secret-of-32-bytes-or-more');
        $store  = new DbalAppealStore($this->connection, new TableNames(), $writer);
        $data   = new DbalPersonalData($this->connection, new TableNames(), $writer, $keys);
        for ($i = 1; $i <= 3; ++$i) {
            $store->submit(new Appeal(sprintf('00000000-0000-7000-8000-%012d', $i), sprintf('%010d', $i), AppealStatus::Open, str_repeat('a', 32), '202612', str_repeat('c', 64), 'm', new DateTimeImmutable('2026-12-17 10:00:00'), contactEmail: 'ada@example.org', contactHash: $keys->contactHash('ada@example.org')));
        }
        $this->decisions->record(new DecisionRecord('00000000-0000-7000-8000-0000000000d2', new DateTimeImmutable('2026-12-17T10:00:00.000000+00:00'), 'kb', 'org-9', 'verified_bot', 'acme.bot', 'acme', 'training', 'high', 'block', 'block', 'zone_rule', 'rule:0', [], str_repeat('a', 32), '202612', str_repeat('b', 64), null, 'kb_show', null, 'v', true));
        $contact = PersonalDataSubject::contact('ada@example.org');
        self::assertSame(3, $data->count($contact)->total());
        self::assertCount(3, $data->export($contact)->records);
        self::assertSame(['appeals' => 3, 'allow_entries_detached' => 0], $data->erase($contact)->counts);
        $tenant = PersonalDataSubject::tenant(new TenantRef('org-9'));
        self::assertSame(['appeals' => 0, 'allow_entries' => 0, 'decisions' => 1, 'aggregates' => 1], $data->count($tenant)->counts);
        self::assertSame(['appeals' => 0, 'allow_entries' => 0, 'decisions' => 1, 'aggregates' => 1], $data->erase($tenant)->counts);
        self::assertSame(0, $data->count($tenant)->total());
    }

    #[Test]
    public function xmlAndAttributeMappingsDescribeTheSameTables(): void
    {
        $xml       = TestDatabase::entityManager($this->connection, 'xml', 'acme_');
        $attribute = TestDatabase::entityManager($this->connection, 'attribute', 'acme_');
        $tool      = static fn (EntityManager $manager): Schema => (new SchemaTool($manager))->getSchemaFromMetadata($manager->getMetadataFactory()->getAllMetadata());
        $fromXml   = $tool($xml);
        $fromAttr  = $tool($attribute);
        self::assertTrue($fromXml->hasTable('acme_ai_guard_decision'));
        self::assertTrue($fromXml->hasTable('acme_ai_guard_daily_stat'));
        self::assertTrue($fromXml->hasTable('acme_ai_guard_catalog_state'));
        self::assertTrue($fromXml->hasTable('acme_ai_guard_allow_entry'));
        self::assertTrue($fromXml->getTable('acme_ai_guard_allow_entry')->hasIndex('acme_ai_guard_allow_entry_active_uniq'));
        self::assertTrue($fromXml->hasTable('acme_ai_guard_appeal'));
        self::assertTrue($fromXml->getTable('acme_ai_guard_appeal')->hasIndex('acme_ai_guard_appeal_open_uniq'));
        $comparator = $this->connection->createSchemaManager()->createComparator();
        self::assertTrue($comparator->compareSchemas($fromXml, $fromAttr)->isEmpty());
        self::assertTrue($fromXml->getTable('acme_ai_guard_decision')->hasIndex('acme_ai_guard_decision_zone_idx'));
        $collation = $fromXml->getTable('acme_ai_guard_decision')->getColumn('zone')->getPlatformOptions()['collation'] ?? null;
        $family    = TestDatabase::family($this->connection);
        self::assertSame(match ($family) {
            'mysql'   => 'utf8mb4_0900_bin',
            'mariadb' => 'utf8mb4_nopad_bin',
            default   => null,
        }, $collation);
        self::assertNull($fromXml->getTable('acme_ai_guard_decision')->getColumn('route_name')->getPlatformOptions()['collation'] ?? null);
    }

    /**
     * A decision record.
     */
    private function record(string $id, bool $storeRow, string $action = 'block', string $at = '2026-12-17T10:00:00.000000+00:00'): DecisionRecord
    {
        return new DecisionRecord($id, new DateTimeImmutable($at), 'kb', null, 'spoofed_bot', 'acme.bot', 'acme', 'training', 'high', $action, $action, 'zone_rule', 'rule:0', ['UA_TOKEN:acme.bot'], str_repeat('a', 32), '202612', str_repeat('b', 64), 'Bot', 'kb_show', 'corr', 'v', $storeRow);
    }
}
