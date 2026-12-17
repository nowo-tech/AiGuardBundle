<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalCatalogStateStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Tests\Support\SequenceIds;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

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
