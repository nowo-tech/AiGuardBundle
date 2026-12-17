<?php

declare(strict_types=1);

/*
 * Race helper: records <count> decisions with one aggregate key (and every <store>-th one as a row) through the
 * bundle's DBAL store, as a separate process. Usage: php record.php <worker> <count> <store-every>.
 */

use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$worker = (int) ($argv[1] ?? 0);
$count  = (int) ($argv[2] ?? 1);
$every  = max(1, (int) ($argv[3] ?? 1));
$conn   = TestDatabase::connection();
$store  = new DbalDecisionStore($conn, new TableNames(), TestDatabase::writer($conn));
for ($i = 0; $i < $count; ++$i) {
    $store->record(new DecisionRecord(
        sprintf('00000000-0000-7000-%04d-%012d', $worker, $i),
        new DateTimeImmutable('2026-12-17T10:00:00.000000+00:00'),
        'kb',
        'org-1',
        'spoofed_bot',
        'acme.bot',
        'acme',
        'training',
        'high',
        'block',
        'block',
        'zone_rule',
        'rule:0',
        [],
        str_repeat('a', 32),
        '202612',
        str_repeat('b', 64),
        null,
        null,
        null,
        'v',
        $i % $every === 0,
    ));
}
echo "done\n";
