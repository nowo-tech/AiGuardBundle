<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\AiGuardBundle\Domain\Rdns\RdnsCandidate;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalRdnsCandidateStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function str_repeat;

/**
 * 0.2.1 S5: the reverse-DNS candidate and negative tables (idempotent capture, the cap drops the oldest, keyed
 * negatives with an expiry, purges) on every test database, and their mapping (XML = attributes, exact collations).
 */
final class RdnsStoreTest extends TestCase
{
    private Connection $connection;

    private DbalRdnsCandidateStore $store;

    protected function setUp(): void
    {
        [$this->connection] = TestDatabase::fresh();
        $this->store        = new DbalRdnsCandidateStore($this->connection, new TableNames('nowo_'), TestDatabase::writer($this->connection));
    }

    #[Test]
    public function candidatesAreCapturedOnceAndCapped(): void
    {
        self::assertTrue($this->store->capture('finder.crawler', '192.0.2.1', '192.0.2.0/24', self::at('10:00:00'), 2, 4));
        self::assertFalse($this->store->capture('finder.crawler', '192.0.2.1', '192.0.2.0/24', self::at('10:05:00'), 2, 4));
        self::assertTrue($this->store->capture('finder.crawler', '2001:db8::1', '2001:db8::/64', self::at('10:01:00'), 2, 4));
        self::assertTrue($this->store->capture('other.crawler', '192.0.2.1', '192.0.2.0/24', self::at('10:02:00'), 2, 4));
        $candidates = $this->store->oldest(10);
        self::assertSame([['finder.crawler', '2001:db8::1', '2026-12-17 10:01:00'], ['other.crawler', '192.0.2.1', '2026-12-17 10:02:00']], array_map(
            static fn (RdnsCandidate $candidate): array => [$candidate->entryId, $candidate->address, $candidate->firstSeen->format('Y-m-d H:i:s')],
            $candidates,
        ));
        self::assertCount(1, $this->store->oldest(1));
        $this->store->delete('finder.crawler', '2001:db8::1');
        self::assertCount(1, $this->store->oldest(10));
    }

    #[Test]
    public function oneNetworkCannotFillTheList(): void
    {
        self::assertTrue($this->store->capture('finder.crawler', '2001:db8::1', '2001:db8::/64', self::at('10:00:00'), 100, 2));
        self::assertTrue($this->store->capture('finder.crawler', '2001:db8::2', '2001:db8::/64', self::at('10:00:01'), 100, 2));
        self::assertFalse($this->store->capture('finder.crawler', '2001:db8::3', '2001:db8::/64', self::at('10:00:02'), 100, 2));
        self::assertTrue($this->store->capture('other.crawler', '2001:db8::3', '2001:db8::/64', self::at('10:00:03'), 100, 2));
        self::assertTrue($this->store->capture('finder.crawler', '2001:db8:0:1::3', '2001:db8:0:1::/64', self::at('10:00:04'), 100, 2));
        self::assertCount(4, $this->store->oldest(10));
    }

    #[Test]
    public function negativesExpireAndArePurged(): void
    {
        $hash = str_repeat('a', 64);
        self::assertFalse($this->store->isNegative($hash, self::at('10:00:00')));
        $this->store->markNegative($hash, 'finder.crawler', self::at('11:00:00'));
        self::assertTrue($this->store->isNegative($hash, self::at('10:59:59')));
        self::assertFalse($this->store->isNegative($hash, self::at('11:00:00')));
        $this->store->markNegative($hash, 'finder.crawler', self::at('12:00:00'));
        self::assertTrue($this->store->isNegative($hash, self::at('11:30:00')));
        $this->store->markNegative(str_repeat('b', 64), 'finder.crawler', self::at('09:00:00'));
        $this->store->capture('finder.crawler', '192.0.2.1', '192.0.2.0/24', self::at('08:00:00'), 10, 4);
        $this->store->capture('finder.crawler', '192.0.2.2', '192.0.2.0/24', self::at('10:00:00'), 10, 4);
        self::assertSame(['candidates' => 1, 'negatives' => 1], $this->store->purge(self::at('09:00:00'), self::at('10:00:00')));
        self::assertSame(['candidates' => 0, 'negatives' => 0], $this->store->purge(self::at('09:00:00'), self::at('10:00:00')));
        self::assertCount(1, $this->store->oldest(10));
    }

    #[Test]
    public function theMappingsDescribeTheSameTables(): void
    {
        $tool     = static fn (EntityManager $manager): Schema => (new SchemaTool($manager))->getSchemaFromMetadata($manager->getMetadataFactory()->getAllMetadata());
        $fromXml  = $tool(TestDatabase::entityManager($this->connection, 'xml', 'acme_'));
        $fromAttr = $tool(TestDatabase::entityManager($this->connection, 'attribute', 'acme_'));
        self::assertTrue($fromXml->getTable('acme_ai_guard_rdns_candidate')->hasIndex('acme_ai_guard_rdns_candidate_seen_idx'));
        self::assertTrue($fromXml->getTable('acme_ai_guard_rdns_candidate')->hasIndex('acme_ai_guard_rdns_candidate_network_idx'));
        self::assertTrue($fromXml->getTable('acme_ai_guard_rdns_negative')->hasIndex('acme_ai_guard_rdns_negative_expires_idx'));
        self::assertTrue($this->connection->createSchemaManager()->createComparator()->compareSchemas($fromXml, $fromAttr)->isEmpty());
        $collation = $fromXml->getTable('acme_ai_guard_rdns_candidate')->getColumn('address')->getPlatformOptions()['collation'] ?? null;
        self::assertSame(match (TestDatabase::family($this->connection)) {
            'mysql'   => 'utf8mb4_0900_bin',
            'mariadb' => 'utf8mb4_nopad_bin',
            default   => null,
        }, $collation);
        self::assertSame($collation, $fromXml->getTable('acme_ai_guard_rdns_negative')->getColumn('addr_hash')->getPlatformOptions()['collation'] ?? null);
    }

    /**
     * A time on the test day (UTC).
     */
    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-17 ' . $time, new DateTimeZone('UTC'));
    }
}
