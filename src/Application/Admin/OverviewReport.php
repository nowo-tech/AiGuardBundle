<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Admin;

use DateInterval;
use DateTimeZone;
use Nowo\AiGuardBundle\Domain\Decision\DailyAggregate;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Psr\Clock\ClockInterface;

use function array_slice;
use function array_values;
use function strcmp;
use function usort;

/**
 * Builds the {@see Overview} from two aggregate reads (last 7 and last 30 UTC days, today included). "Would" counts
 * are hits whose would-action (`block` or `challenge`) is not the action taken: observe zones and dry-run rules.
 */
final readonly class OverviewReport
{
    /**
     * Creates the report.
     */
    public function __construct(private DecisionReaderInterface $reader, private ClockInterface $clock)
    {
    }

    /**
     * The overview as of now.
     */
    public function build(): Overview
    {
        $now   = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $today = $now->format('Y-m-d');
        $week  = $this->reader->aggregates($now->sub(new DateInterval('P6D'))->format('Y-m-d'), $today);
        $month = $this->reader->aggregates($now->sub(new DateInterval('P29D'))->format('Y-m-d'), $today);

        $totals = ['hits' => [7 => 0, 30 => 0], 'blocked' => [7 => 0, 30 => 0], 'would_block' => [7 => 0, 30 => 0], 'would_challenge' => [7 => 0, 30 => 0], 'spoofed' => [7 => 0, 30 => 0]];
        $rows   = [];
        $ops    = [];
        foreach ([7 => $week, 30 => $month] as $days => $aggregates) {
            foreach ($aggregates as $aggregate) {
                $totals['hits'][$days] += $aggregate->hits;
                if ($aggregate->action === Action::Block->value) {
                    $totals['blocked'][$days] += $aggregate->hits;
                }
                $would = self::would($aggregate);
                if ($would === Action::Block->value) {
                    $totals['would_block'][$days] += $aggregate->hits;
                } elseif ($would === Action::Challenge->value) {
                    $totals['would_challenge'][$days] += $aggregate->hits;
                }
                if ($aggregate->verdictClass === VerdictClass::SpoofedBot->value) {
                    $totals['spoofed'][$days] += $aggregate->hits;
                }
                $key = $aggregate->zone . "\0" . $aggregate->verdictClass . "\0" . $aggregate->action;
                $rows[$key] ??= ['zone' => $aggregate->zone, 'verdict_class' => $aggregate->verdictClass, 'action' => $aggregate->action, 'hits_7' => 0, 'hits_30' => 0, 'would_7' => 0];
                $rows[$key]['hits_' . $days] += $aggregate->hits;
                if ($days === 7 && $would !== null) {
                    $rows[$key]['would_7'] += $aggregate->hits;
                }
                if ($aggregate->operatorId !== '') {
                    $ops[$aggregate->operatorId] ??= ['operator' => $aggregate->operatorId, 'hits_7' => 0, 'hits_30' => 0];
                    $ops[$aggregate->operatorId]['hits_' . $days] += $aggregate->hits;
                }
            }
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [$b['hits_30'], $a['zone'], $a['verdict_class'], $a['action']] <=> [$a['hits_30'], $b['zone'], $b['verdict_class'], $b['action']]);
        $ops = array_values($ops);
        usort($ops, static fn (array $a, array $b): int => $b['hits_30'] <=> $a['hits_30'] ?: strcmp($a['operator'], $b['operator']));

        return new Overview(
            $today,
            $totals['hits'],
            $totals['blocked'],
            $totals['would_block'],
            $totals['would_challenge'],
            $totals['spoofed'],
            $rows,
            array_slice($ops, 0, Overview::TOP_OPERATORS),
        );
    }

    /**
     * The would-action of an aggregate when it interrupts and was not applied (`block` / `challenge`), else null.
     */
    private static function would(DailyAggregate $aggregate): ?string
    {
        if ($aggregate->wouldAction === $aggregate->action) {
            return null;
        }

        return $aggregate->wouldAction === Action::Block->value || $aggregate->wouldAction === Action::Challenge->value ? $aggregate->wouldAction : null;
    }
}
