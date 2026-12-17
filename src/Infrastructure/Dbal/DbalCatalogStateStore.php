<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;

use function array_slice;
use function is_numeric;
use function is_string;
use function max;
use function sprintf;

/**
 * Catalog sync history on DBAL: one row per source and sync, written in one write unit per sync; the newest rows per
 * source are kept (`retention.catalog_states_per_source`).
 */
final readonly class DbalCatalogStateStore implements CatalogStateStoreInterface
{
    /**
     * Creates the dbal catalog state store.
     */
    public function __construct(private Connection $connection, private TableNames $tables, private WriteRunnerInterface $writes, private IdGeneratorInterface $ids)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(array $states): void
    {
        if ($states === []) {
            return;
        }
        $this->writes->write(function () use ($states): void { // @igor-ignore - called at once inside one write unit; nothing kept
            foreach ($states as $state) {
                $this->connection->insert($this->tables->catalogState(), [
                    'id'              => $this->ids->rowId(),
                    'source_url'      => $state->sourceUrl,
                    'catalog_version' => $state->catalogVersion,
                    'checked_at'      => $state->checkedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    'status'          => $state->status,
                    'content_hash'    => $state->contentHash,
                    'prefix_count'    => $state->prefixCount,
                    'error_code'      => $state->errorCode,
                ]);
            }
        });
    }

    /**
     * {@inheritDoc}
     */
    public function latest(): array
    {
        $rows = $this->connection->fetchAllAssociative(sprintf(
            'SELECT source_url, catalog_version, checked_at, status, content_hash, prefix_count, error_code FROM %s ORDER BY checked_at, id',
            $this->tables->catalogState(),
        ));
        $latest = [];
        foreach ($rows as $row) {
            $state = self::state($row);
            if ($state instanceof CatalogState) {
                $latest[$state->sourceUrl] = $state;
            }
        }

        return $latest;
    }

    /**
     * {@inheritDoc}
     */
    public function trim(int $keepPerSource): int
    {
        $table   = $this->tables->catalogState();
        $deleted = 0;
        foreach ($this->connection->fetchFirstColumn(sprintf('SELECT DISTINCT source_url FROM %s', $table)) as $url) {
            $ids = $this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE source_url = ? ORDER BY checked_at DESC, id DESC', $table), [$url]);
            $old = array_slice($ids, max(0, $keepPerSource));
            if ($old === []) {
                continue;
            }
            $deleted += (int) $this->writes->write(fn (): int => (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id IN (?)', $table), [$old], [ArrayParameterType::STRING]));
        }

        return $deleted;
    }

    /**
     * A row as a state (null for a malformed row).
     *
     * @param array<string, mixed> $row
     */
    private static function state(array $row): ?CatalogState
    {
        $checked = is_string($row['checked_at'] ?? null) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $row['checked_at'], new DateTimeZone('UTC')) : false;
        if ($checked === false || !is_string($row['source_url']) || !is_string($row['catalog_version']) || !is_string($row['status'])) {
            return null;
        }

        return new CatalogState(
            $row['source_url'],
            $row['catalog_version'],
            $checked,
            $row['status'],
            is_string($row['content_hash']) ? $row['content_hash'] : null,
            is_numeric($row['prefix_count']) ? (int) $row['prefix_count'] : 0,
            is_string($row['error_code']) ? $row['error_code'] : null,
        );
    }
}
