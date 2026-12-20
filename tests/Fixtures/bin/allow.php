<?php

declare(strict_types=1);

/*
 * Race helper for database allow entries, as a separate process.
 *   php allow.php create <worker>             creates the same entry (one key) as every other worker: prints
 *                                              "created" or "duplicate"
 *   php allow.php compile <worker> <count> <file>  creates <count> entries of its own and compiles the snapshot
 *                                              after each one, reading the file back every time: prints "done"
 */

use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotFile;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotWriter;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalAllowEntriesStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use Symfony\Component\Clock\MockClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$mode   = $argv[1] ?? 'create';
$worker = (int) ($argv[2] ?? 0);
$conn   = TestDatabase::connection();
$store  = new DbalAllowEntriesStore($conn, new TableNames(), TestDatabase::writer($conn));
$clock  = new MockClock('2026-12-17 10:00:00', 'UTC');
$entry  = static fn (string $id, string $value): AllowEntry => new AllowEntry($id, AllowEntryKind::Cidr, $value, 'kb', null, 'race', AllowEntrySource::Manual, null, 'worker-' . $worker, $clock->now(), $clock->now()->modify('+1 day'));

if ($mode === 'create') {
    try {
        $store->create($entry(sprintf('00000000-0000-7000-8000-%012d', $worker), '192.0.2.0/24'), $clock->now());
        echo "created\n";
    } catch (AllowEntryException $exception) {
        echo $exception->reason . "\n";
    }
    exit(0);
}

$count  = (int) ($argv[3] ?? 1);
$file   = new AllowSnapshotFile((string) ($argv[4] ?? ''));
$writer = new AllowSnapshotWriter($store, $file, $clock);
for ($i = 0; $i < $count; ++$i) {
    $store->create($entry(sprintf('00000000-0000-7000-9%03d-%012d', $worker, $i), sprintf('10.%d.%d.0/24', $worker, $i)), $clock->now());
    $writer->compile();
    $file->load();
}
echo "done\n";
