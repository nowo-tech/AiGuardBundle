<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealException;
use Nowo\AiGuardBundle\Domain\Appeal\AppealFilter;
use Nowo\AiGuardBundle\Domain\Appeal\AppealPage;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Appeal\RuleAcceptance;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;

use function array_slice;
use function array_values;
use function count;
use function implode;
use function is_numeric;
use function is_string;
use function max;
use function sprintf;

/**
 * Appeals on DBAL (0.2 S4). One open appeal per reference on every platform: `open_key` holds the reference while
 * the appeal is open (unique, null once resolved), so two concurrent submissions give one row, the second merged into
 * it (`submissions + 1`). Resolution is a versioned update from `open` (`version` = the version shown), so a stale form
 * changes nothing. Every write is one write unit; reads are for the admin pages, the status page and the purge.
 */
final readonly class DbalAppealStore implements AppealStoreInterface
{
    /** Columns read. */
    public const COLUMNS = 'id, reference, decision_id, status, zone, tenant_ref, verdict_class, operator_id, reason_code, rule_ref, action, ip_prefix_hash, key_epoch, allow_key, message, contact_email, contact_hash, submissions, created_at, resolved_at, resolved_by, resolution_note, allow_entry_id, version';

    /** Rows changed per purge chunk. */
    private const CHUNK = 500;

    /** Actor of the purge. */
    private const SYSTEM = 'system:expired';

    /**
     * Creates the store.
     */
    public function __construct(private Connection $connection, private TableNames $tables, private WriteRunnerInterface $writes)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function submit(Appeal $appeal): Appeal
    {
        $table = $this->tables->appeal();

        // @igor-ignore - called at once inside one write unit; nothing kept
        $work = function () use ($appeal, $table): Appeal {
            $merged = (int) $this->connection->executeStatement(sprintf('UPDATE %s SET submissions = submissions + 1 WHERE open_key = ?', $table), [$appeal->reference]);
            if ($merged === 0) {
                $this->connection->insert($table, [
                    'id'              => $appeal->id,
                    'reference'       => $appeal->reference,
                    'decision_id'     => null,
                    'status'          => AppealStatus::Open->value,
                    'zone'            => null,
                    'tenant_ref'      => null,
                    'verdict_class'   => null,
                    'operator_id'     => null,
                    'reason_code'     => null,
                    'rule_ref'        => null,
                    'action'          => null,
                    'ip_prefix_hash'  => $appeal->ipPrefixHash,
                    'key_epoch'       => $appeal->keyEpoch,
                    'allow_key'       => $appeal->allowKey,
                    'message'         => $appeal->message,
                    'contact_email'   => $appeal->contactEmail,
                    'contact_hash'    => $appeal->contactHash,
                    'submissions'     => 1,
                    'created_at'      => self::date($appeal->createdAt),
                    'resolved_at'     => null,
                    'resolved_by'     => null,
                    'resolution_note' => null,
                    'allow_entry_id'  => null,
                    'version'         => 1,
                    'open_key'        => $appeal->reference,
                ]);
            }
            $row = $this->connection->fetchAssociative(sprintf('SELECT %s FROM %s WHERE open_key = ?', self::COLUMNS, $table), [$appeal->reference]);

            return ($row === false ? null : self::appeal($row)) ?? throw AppealException::notFound();
        };
        try {
            return $this->writes->write($work);
        } catch (UniqueConstraintViolationException) {
            // a concurrent submission opened the appeal first: a second unit merges into it
            return $this->writes->write($work);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function attachDecision(string $id, StoredDecision $decision): void
    {
        $table = $this->tables->appeal();
        $this->writes->write(fn (): int => (int) $this->connection->executeStatement(
            sprintf('UPDATE %s SET decision_id = ?, zone = ?, tenant_ref = ?, verdict_class = ?, operator_id = ?, reason_code = ?, rule_ref = ?, action = ? WHERE id = ? AND decision_id IS NULL', $table),
            [$decision->id, $decision->zone, $decision->tenant, $decision->verdictClass, $decision->operatorId, $decision->reasonCode, $decision->ruleRef, $decision->action, $id],
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?Appeal
    {
        $row = $this->connection->fetchAssociative(sprintf('SELECT %s FROM %s WHERE id = ?', self::COLUMNS, $this->tables->appeal()), [$id]);

        return $row === false ? null : self::appeal($row);
    }

    /**
     * {@inheritDoc}
     */
    public function page(AppealFilter $filter, ?DecisionCursor $after, int $limit): AppealPage
    {
        $where  = ['1 = 1'];
        $params = [];
        if ($filter->status instanceof AppealStatus) {
            $where[]  = 'status = ?';
            $params[] = $filter->status->value;
        }
        if ($filter->zone !== null) {
            $where[]  = 'zone = ?';
            $params[] = $filter->zone;
        }
        if ($filter->tenant instanceof TenantRef) {
            $where[]  = 'tenant_ref = ?';
            $params[] = $filter->tenant->value;
        }
        if ($filter->reference instanceof DecisionReference) {
            $where[]  = 'reference = ?';
            $params[] = $filter->reference->value;
        }
        if ($after instanceof DecisionCursor) {
            $where[]  = '(created_at < ? OR (created_at = ? AND id < ?))';
            $params[] = $after->createdAt;
            $params[] = $after->createdAt;
            $params[] = $after->id;
        }
        $limit = max(1, $limit);
        $rows  = $this->connection->fetchAllAssociative(sprintf(
            'SELECT %s FROM %s WHERE %s ORDER BY created_at DESC, id DESC LIMIT %d',
            self::COLUMNS,
            $this->tables->appeal(),
            implode(' AND ', $where),
            $limit + 1,
        ), $params);
        $appeals = self::appeals(array_slice($rows, 0, $limit));
        $last    = $appeals[count($appeals) - 1] ?? null;

        return new AppealPage($appeals, count($rows) > $limit && $last instanceof Appeal ? new DecisionCursor(self::date($last->createdAt), $last->id) : null);
    }

    /**
     * {@inheritDoc}
     */
    public function countOpen(): int
    {
        $count = $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE status = ?', $this->tables->appeal()), [AppealStatus::Open->value]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * {@inheritDoc}
     */
    public function latestFor(string $reference, string $allowKey): ?Appeal
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT %s FROM %s WHERE reference = ? AND allow_key = ? ORDER BY created_at DESC, id DESC LIMIT 1', self::COLUMNS, $this->tables->appeal()),
            [$reference, $allowKey],
        );

        return $row === false ? null : self::appeal($row);
    }

    /**
     * {@inheritDoc}
     */
    public function resolve(string $id, int $version, AppealStatus $status, string $actor, string $note, ?string $allowEntryId, DateTimeImmutable $now): Appeal
    {
        $table = $this->tables->appeal();

        // @igor-ignore - called at once inside one write unit; nothing kept
        return $this->writes->write(function () use ($id, $version, $status, $actor, $note, $allowEntryId, $now, $table): Appeal {
            $changed = (int) $this->connection->executeStatement(
                sprintf('UPDATE %s SET status = ?, resolved_at = ?, resolved_by = ?, resolution_note = ?, allow_entry_id = ?, open_key = NULL, version = version + 1 WHERE id = ? AND version = ? AND status = ?', $table),
                [$status->value, self::date($now), $actor, $note, $allowEntryId, $id, $version, AppealStatus::Open->value],
            );
            $appeal = $this->find($id) ?? throw AppealException::notFound();
            if ($changed !== 1) {
                throw $appeal->status === AppealStatus::Open ? AppealException::stale() : AppealException::notOpen();
            }

            return $appeal;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function acceptance(DateTimeImmutable $since): array
    {
        $rows = $this->connection->fetchAllAssociative(
            sprintf('SELECT rule_ref, status, COUNT(*) AS n FROM %s WHERE status IN (?, ?) AND resolved_at >= ? GROUP BY rule_ref, status', $this->tables->appeal()),
            [AppealStatus::Approved->value, AppealStatus::Rejected->value, self::date($since)],
        );
        $rules = [];
        foreach ($rows as $row) {
            $rule  = is_string($row['rule_ref']) ? $row['rule_ref'] : '';
            $count = is_numeric($row['n']) ? (int) $row['n'] : 0;
            $rules[$rule] ??= [0, 0];
            $rules[$rule][0] += $count;
            if ($row['status'] === AppealStatus::Approved->value) {
                $rules[$rule][1] += $count;
            }
        }
        $acceptance = [];
        foreach ($rules as $rule => [$resolved, $approved]) {
            $acceptance[] = new RuleAcceptance($rule === '' ? null : $rule, $resolved, $approved);
        }

        return $acceptance;
    }

    /**
     * {@inheritDoc}
     */
    public function purge(DateTimeImmutable $before, DateTimeImmutable $now): array
    {
        $table  = $this->tables->appeal();
        $cutoff = self::date($before);
        $counts = ['expired' => 0, 'deleted' => 0];
        do {
            $ids = $this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE status = ? AND created_at < ? ORDER BY id LIMIT %d', $table, self::CHUNK), [AppealStatus::Open->value, $cutoff]);
            if ($ids !== []) {
                $counts['expired'] += (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(
                    sprintf("UPDATE %s SET status = ?, open_key = NULL, resolved_at = ?, resolved_by = ?, message = '', contact_email = NULL, contact_hash = NULL, version = version + 1 WHERE status = ? AND id IN (?)", $table),
                    [AppealStatus::Expired->value, self::date($now), self::SYSTEM, AppealStatus::Open->value, array_values($ids)],
                    [4 => ArrayParameterType::STRING],
                ));
            }
        } while (count($ids) >= self::CHUNK);
        do {
            $ids = $this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE status <> ? AND resolved_at < ? ORDER BY id LIMIT %d', $table, self::CHUNK), [AppealStatus::Open->value, $cutoff]);
            if ($ids !== []) {
                $counts['deleted'] += (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id IN (?)', $table), [array_values($ids)], [ArrayParameterType::STRING]));
            }
        } while (count($ids) >= self::CHUNK);

        return $counts;
    }

    /**
     * Rows as appeals (malformed rows skipped).
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<Appeal>
     */
    public static function appeals(array $rows): array
    {
        $appeals = [];
        foreach ($rows as $row) {
            $appeal = self::appeal($row);
            if ($appeal instanceof Appeal) {
                $appeals[] = $appeal;
            }
        }

        return $appeals;
    }

    /**
     * A date as stored (UTC, seconds).
     */
    public static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * A stored date (null for null or malformed).
     */
    private static function parse(mixed $value): ?DateTimeImmutable
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, new DateTimeZone('UTC')) : false;

        return $date === false ? null : $date;
    }

    /**
     * A nullable text column.
     */
    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * A row as an appeal (null for a malformed row).
     *
     * @param array<string, mixed> $row
     */
    private static function appeal(array $row): ?Appeal
    {
        $status    = AppealStatus::tryFrom(is_string($row['status']) ? $row['status'] : '');
        $createdAt = self::parse($row['created_at']);
        if (!$status instanceof AppealStatus || !$createdAt instanceof DateTimeImmutable || !is_string($row['id']) || !is_string($row['reference'])
            || !is_string($row['ip_prefix_hash']) || !is_string($row['key_epoch']) || !is_string($row['allow_key']) || !is_string($row['message'])) {
            return null;
        }

        return new Appeal(
            $row['id'],
            $row['reference'],
            $status,
            $row['ip_prefix_hash'],
            $row['key_epoch'],
            $row['allow_key'],
            $row['message'],
            $createdAt,
            self::text($row['decision_id']),
            self::text($row['zone']),
            self::text($row['tenant_ref']),
            self::text($row['verdict_class']),
            self::text($row['operator_id']),
            self::text($row['reason_code']),
            self::text($row['rule_ref']),
            self::text($row['action']),
            self::text($row['contact_email']),
            self::text($row['contact_hash']),
            is_numeric($row['submissions']) ? (int) $row['submissions'] : 1,
            self::parse($row['resolved_at']),
            self::text($row['resolved_by']),
            self::text($row['resolution_note']),
            self::text($row['allow_entry_id']),
            is_numeric($row['version']) ? (int) $row['version'] : 1,
        );
    }
}
