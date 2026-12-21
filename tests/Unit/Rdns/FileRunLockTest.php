<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Rdns;

use Nowo\AiGuardBundle\Application\Rdns\RdnsVerifier;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\RdnsRunLockInterface;
use Nowo\AiGuardBundle\Infrastructure\Rdns\FileRunLock;
use Nowo\AiGuardBundle\Tests\Support\FakeResolver;
use Nowo\AiGuardBundle\Tests\Support\InMemoryRangesStore;
use Nowo\AiGuardBundle\Tests\Support\InMemoryRdnsCandidates;
use Nowo\AiGuardBundle\Tests\Support\RecordingDispatcher;
use Nowo\AiGuardBundle\Tests\Support\StaticCatalogData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

use function fclose;
use function flock;
use function fopen;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

use const LOCK_EX;
use const LOCK_NB;

/**
 * 0.2.1, audit ZNW-L5: two verify runs never overlap; the second one skips.
 */
final class FileRunLockTest extends TestCase
{
    #[Test]
    public function theLockRunsTheWorkOnceAtATime(): void
    {
        $path = sys_get_temp_dir() . '/nowo-ai-guard-unit/' . uniqid('', true) . '/var/ranges.json.rdns.lock';
        $lock = new FileRunLock($path);
        self::assertSame(42, $lock->exclusive(static fn (): int => 42));
        self::assertNull($lock->exclusive(static fn (): ?int => $lock->exclusive(static fn (): int => 1)), 'not re-entrant');

        $held = fopen($path, 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));
        self::assertNull($lock->exclusive(static fn (): int => 1));
        fclose($held);

        try {
            $lock->exclusive(static fn (): never => throw new RuntimeException('boom'));
            self::fail('The error of the work was hidden.');
        } catch (RuntimeException) {
            self::assertSame(2, $lock->exclusive(static fn (): int => 2), 'released after an error');
        }
    }

    #[Test]
    public function anUnopenableLockFileFailsTheRun(): void
    {
        $dir = sys_get_temp_dir() . '/nowo-ai-guard-unit/' . uniqid('', true);
        mkdir($dir . '/lock', 0o777, true);
        $this->expectExceptionObject(new CatalogException('SNAPSHOT_UNWRITABLE', 'The reverse-DNS lock file cannot be opened.'));
        (new FileRunLock($dir . '/lock'))->exclusive(static fn (): int => 1);
    }

    #[Test]
    public function aLockedRunIsReportedAsSkipped(): void
    {
        $held = new class implements RdnsRunLockInterface {
            public function exclusive(callable $work): mixed
            {
                return null;
            }
        };
        $resolver = new FakeResolver();
        $report   = (new RdnsVerifier(new StaticCatalogData(), new InMemoryRangesStore(), new InMemoryRdnsCandidates(), $resolver, new RecordingDispatcher(), new MockClock(), 'secret', lock: $held))->run();
        self::assertTrue($report->locked);
        self::assertSame(0, $report->checked);
        self::assertSame([], $resolver->asked);
    }
}
