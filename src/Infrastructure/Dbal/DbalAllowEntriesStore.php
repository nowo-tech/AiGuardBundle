<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryPage;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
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
 * Database allow entries on DBAL (0.2 S2). One entry in force per kind, value, zone and tenant: the `active_key`
 * column (unique, null once revoked or replaced) enforces it on every platform, so two concurrent creates of the same
 * entry give one row and one `duplicate`. Revocation is a versioned update (`version` = the version shown, still in
 * force), so a stale form changes nothing. Every write is one write unit; reads are for the admin pages and the
 * snapshot compile only.
 */
final readonly class DbalAllowEntriesStore implements AllowEntriesStoreInterface
{
    /** Columns read. */
    private const COLUMNS = 'id, kind, value, zone, tenant_ref, reason, source, appeal_id, created_by, created_at, expires_at, revoked_at, revoked_by, version';

    /** Rows deleted per purge chunk. */
    private const CHUNK = 500;

    /**
     * Creates the store.
     */
    public function __construct(private Connection $connection, private TableNames $tables, private WriteRunnerInterface $writes)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function create(AllowEntry $entry, DateTimeImmutable $now): void
    {
        $table = $this->tables->allowEntry();
        $key   = $entry->activeKey();
        // @igor-ignore - called at once inside one write unit; nothing kept
        $this->writes->write(function () use ($entry, $now, $table, $key): void {
            // An expired entry with the same key no longer blocks a new one: it keeps its history, not the key. An
            // entry in force keeps it, and the unique index refuses the insert (also against a concurrent writer).
            $this->connection->executeStatement(sprintf('UPDATE %s SET active_key = NULL WHERE active_key = ? AND expires_at <= ?', $table), [$key, self::date($now)]);
            try {
                $this->connection->insert($table, [
                    'id'         => $entry->id,
                    'kind'       => $entry->kind->value,
                    'value'      => $entry->value,
                    'zone'       => $entry->zone,
                    'tenant_ref' => $entry->tenant,
                    'reason'     => $entry->reason,
                    'source'     => $entry->source->value,
                    'appeal_id'  => $entry->appealId,
                    'created_by' => $entry->createdBy,
                    'created_at' => self::date($entry->createdAt),
                    'expires_at' => self::date($entry->expiresAt),
                    'revoked_at' => null,
                    'revoked_by' => null,
                    'version'    => $entry->version,
                    'active_key' => $key,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw AllowEntryException::duplicate();
            }
        });
    }

    /**
     * {@inheritDoc}
     */
    public function revoke(string $id, int $version, string $actor, DateTimeImmutable $now): AllowEntry
    {
        $table = $this->tables->allowEntry();

        // @igor-ignore - called at once inside one write unit; nothing kept
        return $this->writes->write(function () use ($id, $version, $actor, $now, $table): AllowEntry {
            $changed = (int) $this->connection->executeStatement(
                sprintf('UPDATE %s SET revoked_at = ?, revoked_by = ?, active_key = NULL, version = version + 1 WHERE id = ? AND version = ? AND revoked_at IS NULL', $table),
                [self::date($now), $actor, $id, $version],
            );
            $entry = $this->find($id);
            if (!$entry instanceof AllowEntry) {
                throw AllowEntryException::notFound();
            }
            if ($changed !== 1) {
                throw AllowEntryException::stale();
            }

            return $entry;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?AllowEntry
    {
        $row = $this->connection->fetchAssociative(sprintf('SELECT %s FROM %s WHERE id = ?', self::COLUMNS, $this->tables->allowEntry()), [$id]);

        return $row === false ? null : self::entry($row);
    }

    /**
     * {@inheritDoc}
     */
    public function page(AllowEntryFilter $filter, ?DecisionCursor $after, int $limit, DateTimeImmutable $now): AllowEntryPage
    {
        $where  = ['1 = 1'];
        $params = [];
        $at     = self::date($now);
        if ($filter->status === AllowEntryStatus::Active) {
            $where[]  = 'revoked_at IS NULL AND expires_at > ?';
            $params[] = $at;
        } elseif ($filter->status === AllowEntryStatus::Expired) {
            $where[]  = 'revoked_at IS NULL AND expires_at <= ?';
            $params[] = $at;
        } elseif ($filter->status === AllowEntryStatus::Revoked) {
            $where[] = 'revoked_at IS NOT NULL';
        }
        if ($filter->kind instanceof AllowEntryKind) {
            $where[]  = 'kind = ?';
            $params[] = $filter->kind->value;
        }
        if ($filter->zone === AllowEntryFilter::ALL_ZONES) {
            $where[] = 'zone IS NULL';
        } elseif ($filter->zone !== null) {
            $where[]  = 'zone = ?';
            $params[] = $filter->zone;
        }
        if ($filter->tenant instanceof TenantRef) {
            $where[]  = 'tenant_ref = ?';
            $params[] = $filter->tenant->value;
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
            $this->tables->allowEntry(),
            implode(' AND ', $where),
            $limit + 1,
        ), $params);
        $entries = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $entry = self::entry($row);
            if ($entry instanceof AllowEntry) {
                $entries[] = $entry;
            }
        }
        $last = $entries[count($entries) - 1] ?? null;

        return new AllowEntryPage($entries, count($rows) > $limit && $last instanceof AllowEntry ? new DecisionCursor(self::date($last->createdAt), $last->id) : null);
    }

    /**
     * {@inheritDoc}
     */
    public function active(DateTimeImmutable $now): array
    {
        $rows = $this->connection->fetchAllAssociative(
            sprintf('SELECT %s FROM %s WHERE revoked_at IS NULL AND expires_at > ? ORDER BY created_at, id', self::COLUMNS, $this->tables->allowEntry()),
            [self::date($now)],
        );
        $entries = [];
        foreach ($rows as $row) {
            $entry = self::entry($row);
            if ($entry instanceof AllowEntry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * {@inheritDoc}
     */
    public function purge(DateTimeImmutable $before): int
    {
        $table   = $this->tables->allowEntry();
        $cutoff  = self::date($before);
        $deleted = 0;
        do {
            $ids = $this->connection->fetchFirstColumn(
                sprintf('SELECT id FROM %s WHERE (revoked_at IS NOT NULL AND revoked_at < ?) OR (revoked_at IS NULL AND expires_at < ?) ORDER BY id LIMIT %d', $table, self::CHUNK),
                [$cutoff, $cutoff],
            );
            if ($ids === []) {
                break;
            }
            $deleted += (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(
                sprintf('DELETE FROM %s WHERE id IN (?)', $table),
                [array_values($ids)],
                [ArrayParameterType::STRING],
            ));
        } while (count($ids) >= self::CHUNK);

        return $deleted;
    }

    /**
     * A date as stored (UTC, seconds).
     */
    private static function date(DateTimeImmutable $date): string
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
     * A row as an entry (null for a malformed row).
     *
     * @param array<string, mixed> $row
     */
    private static function entry(array $row): ?AllowEntry
    {
        $kind      = AllowEntryKind::tryFrom(is_string($row['kind']) ? $row['kind'] : '');
        $source    = AllowEntrySource::tryFrom(is_string($row['source']) ? $row['source'] : '');
        $createdAt = self::parse($row['created_at']);
        $expiresAt = self::parse($row['expires_at']);
        if (!$kind instanceof AllowEntryKind || !$source instanceof AllowEntrySource || !$createdAt instanceof DateTimeImmutable || !$expiresAt instanceof DateTimeImmutable
            || !is_string($row['id']) || !is_string($row['value']) || !is_string($row['reason']) || !is_string($row['created_by'])) {
            return null;
        }

        return new AllowEntry(
            $row['id'],
            $kind,
            $row['value'],
            is_string($row['zone']) ? $row['zone'] : null,
            is_string($row['tenant_ref']) ? $row['tenant_ref'] : null,
            $row['reason'],
            $source,
            is_string($row['appeal_id']) ? $row['appeal_id'] : null,
            $row['created_by'],
            $createdAt,
            $expiresAt,
            self::parse($row['revoked_at']),
            is_string($row['revoked_by']) ? $row['revoked_by'] : null,
            is_numeric($row['version']) ? (int) $row['version'] : 1,
        );
    }
}
