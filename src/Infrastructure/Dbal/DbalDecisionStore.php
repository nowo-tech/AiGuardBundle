<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Port\DecisionReferenceBackfillInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;

use function array_fill;
use function array_keys;
use function array_values;
use function count;
use function implode;
use function is_numeric;
use function is_scalar;
use function json_encode;
use function max;
use function sprintf;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Decision rows and daily aggregates on DBAL (contract section 13.1). One write unit per decision: the row is
 * inserted idempotently by id (a redelivered message does not duplicate it, and its aggregate is then not counted
 * again), the aggregate is an atomic upsert (`hits = hits + 1`), so concurrent requests never lose a count and never
 * wait on each other beyond one row lock.
 */
final readonly class DbalDecisionStore implements DecisionStoreInterface, DecisionReferenceBackfillInterface
{
    /** Columns of the aggregate key. */
    private const STAT_KEY = ['day', 'zone', 'tenant_ref', 'verdict_class', 'operator_id', 'purpose', 'action', 'would_action'];

    /**
     * Creates the dbal decision store.
     */
    public function __construct(private Connection $connection, private TableNames $tables, private WriteRunnerInterface $writes)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(DecisionRecord $record): void
    {
        $this->writes->write(function () use ($record): void { // @igor-ignore - called at once inside one write unit; nothing kept
            if ($record->storeRow && $this->insertRow($record) === 0) {
                return;
            }
            $this->countHit($record);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function purgeDecisions(DateTimeImmutable $before, int $chunk = 1000): int
    {
        $table   = $this->tables->decision();
        $cutoff  = $before->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $deleted = 0;
        do {
            $ids = $this->connection->fetchFirstColumn(
                sprintf('SELECT id FROM %s WHERE created_at < ? ORDER BY created_at LIMIT %d', $table, max(1, $chunk)),
                [$cutoff],
            );
            if ($ids === []) {
                break;
            }
            $deleted += (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(
                sprintf('DELETE FROM %s WHERE id IN (?)', $table),
                [array_values($ids)],
                [ArrayParameterType::STRING],
            ));
        } while (count($ids) >= $chunk);

        return $deleted;
    }

    /**
     * {@inheritDoc}
     */
    public function purgeAggregates(DateTimeImmutable $before): int
    {
        $day = $before->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');

        return (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE day < ?', $this->tables->dailyStat()), [$day]));
    }

    /**
     * {@inheritDoc}
     */
    public function backfillReferences(int $chunk = 1000, string $afterId = ''): ?string
    {
        $table = $this->tables->decision();
        $ids   = $this->connection->fetchFirstColumn(
            sprintf('SELECT id FROM %s WHERE reference IS NULL AND id > ? ORDER BY id LIMIT %d', $table, max(1, $chunk)),
            [$afterId],
        );
        if ($ids === []) {
            return null;
        }
        $last = '';
        $refs = [];
        foreach ($ids as $id) {
            $last = is_scalar($id) ? (string) $id : '';
            try {
                $refs[$last] = (new DecisionId($last))->reference();
            } catch (InvalidValueException) {
                // not written by this bundle: left without a reference, skipped by the walk
            }
        }
        $this->writes->write(function () use ($refs, $table): void { // @igor-ignore - called at once inside one write unit; nothing kept
            foreach ($refs as $id => $reference) {
                $this->connection->executeStatement(sprintf('UPDATE %s SET reference = ? WHERE id = ? AND reference IS NULL', $table), [$reference, $id]);
            }
        });

        return $last;
    }

    /**
     * {@inheritDoc}
     */
    public function missingReferences(): int
    {
        $count = $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE reference IS NULL', $this->tables->decision()));

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Inserts the decision row unless its id exists; returns the rows inserted (0 or 1).
     */
    private function insertRow(DecisionRecord $record): int
    {
        $row = [
            'id'              => $record->id,
            'created_at'      => $record->createdAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'key_epoch'       => $record->keyEpoch,
            'zone'            => $record->zone,
            'tenant_ref'      => $record->tenant,
            'verdict_class'   => $record->verdictClass,
            'operator_id'     => $record->operatorId,
            'entry_id'        => $record->entryId,
            'purpose'         => $record->purpose,
            'band'            => $record->band,
            'action'          => $record->action,
            'would_action'    => $record->wouldAction,
            'reason_code'     => $record->reasonCode,
            'rule_ref'        => $record->ruleRef,
            'evidence'        => json_encode($record->evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'ip_prefix_hash'  => $record->ipPrefixHash,
            'ua_hash'         => $record->uaHash,
            'ua_excerpt'      => $record->uaExcerpt,
            'route_name'      => $record->routeName,
            'correlation_id'  => $record->correlationId,
            'catalog_version' => $record->catalogVersion,
            'reference'       => (new DecisionId($record->id))->reference(),
        ];
        $mysql  = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $suffix = $mysql ? 'ON DUPLICATE KEY UPDATE id = id' : 'ON CONFLICT (id) DO NOTHING';

        return (int) $this->connection->executeStatement(
            sprintf('INSERT INTO %s (%s) VALUES (%s) %s', $this->tables->decision(), implode(', ', array_keys($row)), implode(', ', array_fill(0, count($row), '?')), $suffix),
            array_values($row),
        );
    }

    /**
     * Adds one hit to the day's aggregate row.
     */
    private function countHit(DecisionRecord $record): void
    {
        $key   = [$record->day(), $record->zone, $record->tenant ?? '', $record->verdictClass, $record->operatorId ?? '', $record->purpose, $record->action, $record->wouldAction];
        $table = $this->tables->dailyStat();
        $mysql = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $sql   = sprintf(
            'INSERT INTO %s (%s, hits) VALUES (%s, 1) %s',
            $table,
            implode(', ', self::STAT_KEY),
            implode(', ', array_fill(0, count(self::STAT_KEY), '?')),
            $mysql ? 'ON DUPLICATE KEY UPDATE hits = hits + 1' : sprintf('ON CONFLICT (%s) DO UPDATE SET hits = %s.hits + 1', implode(', ', self::STAT_KEY), $table),
        );
        $this->connection->executeStatement($sql, $key, array_fill(0, count($key), ParameterType::STRING));
    }

    /**
     * Daily hits for a day range, grouped by the aggregate key (for reports and tests).
     *
     * @return list<array<string, mixed>>
     */
    public function dailyStats(string $fromDay, string $toDay): array
    {
        return $this->connection->fetchAllAssociative(
            sprintf('SELECT %s, hits FROM %s WHERE day >= ? AND day <= ? ORDER BY day, zone, verdict_class', implode(', ', self::STAT_KEY), $this->tables->dailyStat()),
            [$fromDay, $toDay],
        );
    }
}
