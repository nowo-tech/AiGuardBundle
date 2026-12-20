<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Nowo\AiGuardBundle\Domain\Decision\DailyAggregate;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;

use function array_is_list;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function is_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function json_decode;
use function max;
use function min;
use function sprintf;

/**
 * Admin reads of the decision rows and daily aggregates on DBAL. The list is a keyset page on `(created_at, id)`,
 * newest first (index `created_at`); the reference search uses the `reference` index. Reads only, outside the request
 * path of the guard.
 */
final readonly class DbalDecisionReader implements DecisionReaderInterface
{
    /** Columns of a row. */
    private const COLUMNS = 'id, reference, created_at, zone, tenant_ref, verdict_class, entry_id, operator_id, purpose, band, action, would_action, reason_code, rule_ref, evidence, ip_prefix_hash, key_epoch, ua_excerpt, route_name, correlation_id, catalog_version';

    /** Largest page. */
    public const MAX_LIMIT = 200;

    /**
     * Creates the reader.
     */
    public function __construct(private Connection $connection, private TableNames $tables)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function page(DecisionFilter $filter, ?DecisionCursor $after, int $limit): DecisionPage
    {
        $limit            = max(1, min(self::MAX_LIMIT, $limit));
        [$where, $params] = $this->where($filter);
        if ($after instanceof DecisionCursor) {
            $where[]  = '(created_at < ? OR (created_at = ? AND id < ?))';
            $params[] = $after->createdAt;
            $params[] = $after->createdAt;
            $params[] = $after->id;
        }
        $rows = $this->connection->fetchAllAssociative(
            sprintf('SELECT %s FROM %s%s ORDER BY created_at DESC, id DESC LIMIT %d', self::COLUMNS, $this->tables->decision(), $where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $limit + 1),
            $params,
        );
        $decisions = array_map(self::row(...), array_slice($rows, 0, $limit));
        $next      = count($rows) > $limit && $decisions !== [] ? DecisionCursor::after($decisions[count($decisions) - 1]) : null;

        return new DecisionPage($decisions, $next);
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?StoredDecision
    {
        $row = $this->connection->fetchAssociative(sprintf('SELECT %s FROM %s WHERE id = ?', self::COLUMNS, $this->tables->decision()), [$id]);

        return $row === false ? null : self::row($row);
    }

    /**
     * {@inheritDoc}
     */
    public function aggregates(string $fromDay, string $toDay): array
    {
        $rows = $this->connection->fetchAllAssociative(
            sprintf(
                'SELECT zone, tenant_ref, verdict_class, operator_id, purpose, action, would_action, SUM(hits) AS hits FROM %s WHERE day >= ? AND day <= ? GROUP BY zone, tenant_ref, verdict_class, operator_id, purpose, action, would_action ORDER BY zone, verdict_class, action',
                $this->tables->dailyStat(),
            ),
            [$fromDay, $toDay],
        );

        return array_values(array_map(static fn (array $row): DailyAggregate => new DailyAggregate(
            self::text($row['zone'] ?? null),
            self::text($row['tenant_ref'] ?? null),
            self::text($row['verdict_class'] ?? null),
            self::text($row['operator_id'] ?? null),
            self::text($row['purpose'] ?? null),
            self::text($row['action'] ?? null),
            self::text($row['would_action'] ?? null),
            is_numeric($row['hits'] ?? null) ? (int) $row['hits'] : 0,
        ), $rows));
    }

    /**
     * The WHERE terms and parameters of a filter.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function where(DecisionFilter $filter): array
    {
        $where  = [];
        $params = [];
        $exact  = [
            'zone'          => $filter->zone,
            'verdict_class' => $filter->verdictClass,
            'operator_id'   => $filter->operatorId,
            'action'        => $filter->action,
            'would_action'  => $filter->wouldAction,
            'tenant_ref'    => $filter->tenant?->value,
            'reference'     => $filter->reference?->value,
        ];
        foreach ($exact as $column => $value) {
            if ($value !== null) {
                $where[]  = $column . ' = ?';
                $params[] = $value;
            }
        }
        if ($filter->from instanceof DateTimeImmutable) {
            $where[]  = 'created_at >= ?';
            $params[] = $filter->from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        if ($filter->to instanceof DateTimeImmutable) {
            $where[]  = 'created_at < ?';
            $params[] = $filter->to->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }

        return [$where, $params];
    }

    /**
     * A row as a stored decision.
     *
     * @param array<string, mixed> $row
     */
    private static function row(array $row): StoredDecision
    {
        $evidence = json_decode(self::text($row['evidence'] ?? null), true);
        $codes    = [];
        foreach (is_array($evidence) && array_is_list($evidence) ? $evidence : [] as $code) {
            if (is_string($code)) {
                $codes[] = $code;
            }
        }

        return new StoredDecision(
            self::text($row['id'] ?? null),
            self::nullable($row['reference'] ?? null),
            new DateTimeImmutable(self::text($row['created_at'] ?? null), new DateTimeZone('UTC')),
            self::text($row['zone'] ?? null),
            self::nullable($row['tenant_ref'] ?? null),
            self::text($row['verdict_class'] ?? null),
            self::nullable($row['entry_id'] ?? null),
            self::nullable($row['operator_id'] ?? null),
            self::text($row['purpose'] ?? null),
            self::text($row['band'] ?? null),
            self::text($row['action'] ?? null),
            self::text($row['would_action'] ?? null),
            self::text($row['reason_code'] ?? null),
            self::text($row['rule_ref'] ?? null),
            $codes,
            self::text($row['ip_prefix_hash'] ?? null),
            self::text($row['key_epoch'] ?? null),
            self::nullable($row['ua_excerpt'] ?? null),
            self::nullable($row['route_name'] ?? null),
            self::nullable($row['correlation_id'] ?? null),
            self::text($row['catalog_version'] ?? null),
        );
    }

    /**
     * A column as text (`''` for null).
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A nullable text column (CHAR padding trimmed by the platforms that pad).
     */
    private static function nullable(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
