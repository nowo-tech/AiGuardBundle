<?php

declare(strict_types=1);

/*
 * Race helper for appeals, as a separate process.
 *   php appeal.php <worker>   submits an appeal for the same reference as every other worker (one open appeal per
 *                             reference): prints the id of the appeal it merged into
 */

use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalAppealStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$worker = (int) ($argv[1] ?? 0);
$conn   = TestDatabase::connection();
$store  = new DbalAppealStore($conn, new TableNames(), TestDatabase::writer($conn));
$appeal = $store->submit(new Appeal(sprintf('00000000-0000-7000-8000-%012d', $worker), 'RACE000000', AppealStatus::Open, str_repeat('a', 32), '202612', str_repeat((string) $worker, 64), 'worker ' . $worker, new DateTimeImmutable('2026-12-17 10:00:00')));
echo $appeal->id . "\n";
