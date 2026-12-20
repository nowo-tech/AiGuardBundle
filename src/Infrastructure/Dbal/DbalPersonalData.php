<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataReport;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataSubject;
use Nowo\AiGuardBundle\Domain\Port\AiGuardPersonalDataInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;

use function array_values;
use function count;
use function is_numeric;
use function sprintf;

/**
 * Data subject requests on DBAL (design section 8). A contact is found by the keyed hash of their e-mail
 * (`contact_hash`): count, export (their appeals: id, reference, dates, status, message, contact e-mail, reply) and
 * erase (their appeals deleted; allow entries created from them keep only their HMAC and `source: appeal`, the appeal
 * id cleared). A tenant: its appeals, allow entries, decision rows and daily aggregates are counted, its appeals
 * exported, and everything erased. Deletes run in chunks, each one write unit. Stateless.
 */
final readonly class DbalPersonalData implements AiGuardPersonalDataInterface
{
    /** Rows deleted per chunk. */
    private const CHUNK = 500;

    /**
     * Creates the adapter.
     */
    public function __construct(private Connection $connection, private TableNames $tables, private WriteRunnerInterface $writes, private AppealKeys $keys)
    {
    }

    /**
     * {@inheritDoc}
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function count(PersonalDataSubject $subject): PersonalDataReport
    {
        $counts = [];
        foreach ($this->tablesOf($subject) as $name => [$table, $column, $value]) {
            $count         = $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $table, $column), [$value]);
            $counts[$name] = is_numeric($count) ? (int) $count : 0;
        }

        return new PersonalDataReport($counts);
    }

    /**
     * {@inheritDoc}
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function export(PersonalDataSubject $subject): PersonalDataReport
    {
        [$table, $column, $value] = $this->tablesOf($subject)['appeals'];
        $records                  = [];
        $rows                     = $this->connection->fetchAllAssociative(sprintf('SELECT %s FROM %s WHERE %s = ? ORDER BY created_at, id', DbalAppealStore::COLUMNS, $table, $column), [$value]);
        foreach (DbalAppealStore::appeals($rows) as $appeal) {
            $records[] = [
                'id'          => $appeal->id,
                'reference'   => $appeal->reference,
                'created_at'  => DbalAppealStore::date($appeal->createdAt),
                'status'      => $appeal->status->value,
                'message'     => $appeal->message,
                'contact'     => $appeal->contactEmail,
                'reply'       => $appeal->resolutionNote,
                'resolved_at' => $appeal->resolvedAt === null ? null : DbalAppealStore::date($appeal->resolvedAt),
            ];
        }

        return new PersonalDataReport($this->count($subject)->counts, $records);
    }

    /**
     * {@inheritDoc}
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function erase(PersonalDataSubject $subject): PersonalDataReport
    {
        $counts = [];
        if ($subject->tenant instanceof TenantRef) {
            foreach ($this->tablesOf($subject) as $name => [$table, $column, $value]) {
                $counts[$name] = $this->delete($table, $column, $value);
            }

            return new PersonalDataReport($counts);
        }
        [$table, $column, $value] = $this->tablesOf($subject)['appeals'];
        $counts                   = ['appeals' => 0, 'allow_entries_detached' => 0];
        do {
            $ids = $this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE %s = ? ORDER BY id LIMIT %d', $table, $column, self::CHUNK), [$value]);
            if ($ids !== []) {
                $ids = array_values($ids);
                // @igor-ignore - called at once inside one write unit; nothing kept
                [$detached, $deleted] = $this->writes->write(fn (): array => [
                    (int) $this->connection->executeStatement(sprintf('UPDATE %s SET appeal_id = NULL WHERE appeal_id IN (?)', $this->tables->allowEntry()), [$ids], [ArrayParameterType::STRING]),
                    (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id IN (?)', $table), [$ids], [ArrayParameterType::STRING]),
                ]);
                $counts['allow_entries_detached'] += $detached;
                $counts['appeals'] += $deleted;
            }
        } while (count($ids) >= self::CHUNK);

        return new PersonalDataReport($counts);
    }

    /**
     * The tables holding data of a subject: name => [table, column, value].
     *
     * @throws AllowEntryException
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private function tablesOf(PersonalDataSubject $subject): array
    {
        if ($subject->tenant instanceof TenantRef) {
            $tenant = $subject->tenant->value;

            return [
                'appeals'       => [$this->tables->appeal(), 'tenant_ref', $tenant],
                'allow_entries' => [$this->tables->allowEntry(), 'tenant_ref', $tenant],
                'decisions'     => [$this->tables->decision(), 'tenant_ref', $tenant],
                'aggregates'    => [$this->tables->dailyStat(), 'tenant_ref', $tenant],
            ];
        }

        return ['appeals' => [$this->tables->appeal(), 'contact_hash', $this->keys->contactHash((string) $subject->contact)]];
    }

    /**
     * Deletes the rows of a table whose column has the value, in chunks (by primary key where there is one).
     */
    private function delete(string $table, string $column, string $value): int
    {
        if ($table === $this->tables->dailyStat()) {
            return (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s = ?', $table, $column), [$value]));
        }
        $deleted = 0;
        do {
            $ids = $this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE %s = ? ORDER BY id LIMIT %d', $table, $column, self::CHUNK), [$value]);
            if ($ids !== []) {
                $deleted += (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id IN (?)', $table), [array_values($ids)], [ArrayParameterType::STRING]));
            }
        } while (count($ids) >= self::CHUNK);

        return $deleted;
    }
}
