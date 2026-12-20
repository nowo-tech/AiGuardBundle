<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Nowo\AiGuardBundle\Domain\Port\RdnsCandidateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;
use Nowo\AiGuardBundle\Domain\Rdns\RdnsCandidate;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function count;
use function in_array;
use function is_numeric;
use function is_string;
use function max;
use function sprintf;

/**
 * The reverse-DNS work list on DBAL (0.2.1): `<prefix>ai_guard_rdns_candidate` (entry, raw address, first seen;
 * idempotent insert, oldest rows dropped above the cap) and `<prefix>ai_guard_rdns_negative` (keyed address hash,
 * entry, expiry). Each write is its own short write unit.
 */
final readonly class DbalRdnsCandidateStore implements RdnsCandidateStoreInterface
{
    /** Date format of the columns (UTC). */
    private const DATE = 'Y-m-d H:i:s';

    /**
     * Creates the store.
     */
    /**
     * Creates the store.
     *
     * @param bool $tolerateMissingTables true while `rdns.enabled` is off: the purge counts a table that was never
     *                                    migrated as empty (logged as a notice) instead of failing the other purges
     */
    public function __construct(
        private Connection $connection,
        private TableNames $tables,
        private WriteRunnerInterface $writes,
        private bool $tolerateMissingTables = false,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function capture(string $entryId, string $address, string $network, DateTimeImmutable $now, int $maxCandidates, int $maxPerNetwork): bool
    {
        $table  = $this->tables->rdnsCandidate();
        $listed = $this->connection->fetchFirstColumn(sprintf('SELECT address FROM %s WHERE entry_id = ? AND network = ? LIMIT %d', $table, max(1, $maxPerNetwork)), [$entryId, $network]);
        if (in_array($address, $listed, true) || count($listed) >= $maxPerNetwork) {
            return false;
        }
        $mysql    = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $inserted = (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(
            sprintf('INSERT INTO %s (entry_id, address, network, first_seen) VALUES (?, ?, ?, ?) %s', $table, $mysql ? 'ON DUPLICATE KEY UPDATE entry_id = entry_id' : 'ON CONFLICT (entry_id, address) DO NOTHING'),
            [$entryId, $address, $network, self::date($now)],
        ));
        if ($inserted > 0) {
            $this->trim($table, $maxCandidates);
        }

        return $inserted > 0; // 0: another worker listed it meanwhile
    }

    /**
     * Drops the oldest rows above `$maxCandidates`.
     */
    private function trim(string $table, int $maxCandidates): void
    {
        $count = $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $table));
        $total = is_numeric($count) ? (int) $count : 0;
        if ($total <= $maxCandidates) {
            return;
        }
        $oldest = $this->connection->fetchAllAssociative(sprintf('SELECT entry_id, address FROM %s ORDER BY first_seen, entry_id, address LIMIT %d', $table, max(1, $total - $maxCandidates)));
        $this->writes->write(function () use ($oldest, $table): void { // @igor-ignore - called at once inside one write unit; nothing kept
            foreach ($oldest as $row) {
                $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE entry_id = ? AND address = ?', $table), [$row['entry_id'], $row['address']]);
            }
        });
    }

    /**
     * {@inheritDoc}
     */
    public function oldest(int $limit): array
    {
        $rows       = $this->connection->fetchAllAssociative(sprintf('SELECT entry_id, address, first_seen FROM %s ORDER BY first_seen, entry_id, address LIMIT %d', $this->tables->rdnsCandidate(), max(1, $limit)));
        $candidates = [];
        foreach ($rows as $row) {
            $seen = is_string($row['first_seen']) ? DateTimeImmutable::createFromFormat(self::DATE, $row['first_seen'], new DateTimeZone('UTC')) : false;
            if ($seen !== false && is_string($row['entry_id']) && is_string($row['address'])) {
                $candidates[] = new RdnsCandidate($row['entry_id'], $row['address'], $seen);
            }
        }

        return $candidates;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $entryId, string $address): void
    {
        $this->writes->write(fn (): int => (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE entry_id = ? AND address = ?', $this->tables->rdnsCandidate()), [$entryId, $address]));
    }

    /**
     * {@inheritDoc}
     */
    public function isNegative(string $hash, DateTimeImmutable $now): bool
    {
        return $this->connection->fetchOne(sprintf('SELECT 1 FROM %s WHERE addr_hash = ? AND expires_at > ?', $this->tables->rdnsNegative()), [$hash, self::date($now)]) !== false;
    }

    /**
     * {@inheritDoc}
     */
    public function markNegative(string $hash, string $entryId, DateTimeImmutable $expiresAt): void
    {
        $table   = $this->tables->rdnsNegative();
        $mysql   = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $expires = self::date($expiresAt);
        $this->writes->write(fn (): int => (int) $this->connection->executeStatement(
            sprintf('INSERT INTO %s (addr_hash, entry_id, expires_at) VALUES (?, ?, ?) %s', $table, $mysql ? 'ON DUPLICATE KEY UPDATE expires_at = ?' : 'ON CONFLICT (addr_hash) DO UPDATE SET expires_at = ?'),
            [$hash, $entryId, $expires, $expires],
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function purge(DateTimeImmutable $candidatesBefore, DateTimeImmutable $now): array
    {
        return [
            'candidates' => $this->purgeTable(sprintf('DELETE FROM %s WHERE first_seen < ?', $this->tables->rdnsCandidate()), self::date($candidatesBefore)),
            'negatives'  => $this->purgeTable(sprintf('DELETE FROM %s WHERE expires_at <= ?', $this->tables->rdnsNegative()), self::date($now)),
        ];
    }

    /**
     * One purge delete; a missing table counts as empty only while the check is off (ZNW-v-L1).
     */
    private function purgeTable(string $sql, string $cutOff): int
    {
        try {
            return (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement($sql, [$cutOff]));
        } catch (TableNotFoundException $exception) {
            if (!$this->tolerateMissingTables) {
                throw $exception;
            }
            $this->logger->notice('AI guard reverse-DNS table missing; run the 0.2.1 migration. Nothing purged there.');

            return 0;
        }
    }

    /**
     * A date column value (UTC).
     */
    private static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::DATE);
    }
}
