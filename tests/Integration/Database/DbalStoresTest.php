<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalCatalogStateStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionReader;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Tests\Support\SequenceIds;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function array_map;
use function array_unique;
use function array_values;
use function dirname;
use function sprintf;
use function str_repeat;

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
