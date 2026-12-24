<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Worker;

use Nowo\AiGuardBundle\Domain\Port\CatalogSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Nowo\AiGuardBundle\Infrastructure\Catalog\CacheRangesStore;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\TestKernel;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function array_filter;
use function array_replace_recursive;
use function array_values;
use function str_contains;
use function str_repeat;

/**
 * 0.3 (Beacon spec 298, Kubernetes): two "pods" (two kernels, kept alive, no services resetter) share one cache pool
 * (`catalog.store: cache`). The refresh on pod A writes the ranges once; pod B compiles its own copy after its next
 * generation check, keeps the last good copy while the pool is gone, and picks up a later refresh.
 */
final class SharedRangesTest extends KernelTestCase
{
    private const GPTBOT_SOURCE = 'https://openai.com/gptbot.json';

    #[Test]
    public function twoPodsShareTheRangesOfOneRefresh(): void
    {
        $filesystem = new Filesystem();
        $filesystem->remove(TestKernel::sharedPoolDirectory());
        $this->boot(self::shared(), ['fake_fetcher' => true, 'shared_ranges' => true]);
        self::assertInstanceOf(CacheRangesStore::class, $this->container()->get(RangesStoreInterface::class));
        /** @var array<string, mixed> $podConfig */
        $podConfig = array_replace_recursive(self::shared(), ['catalog' => ['refresh_seconds' => 6]]);
        $podB      = new TestKernel($podConfig, ['shared_ranges' => true]);
        $podB->boot();

        try {
            $b      = self::get($podB, CatalogSnapshotProviderInterface::class, CatalogSnapshotProviderInterface::class);
            $clockB = self::get($podB, 'test.mock_clock', MockClock::class);
            self::assertSame([], $b->current()->sources(), 'nothing refreshed yet: the catalog without ranges');

            [$code, $out] = $this->command('nowo:ai-guard:catalog:sync', ['--source' => self::GPTBOT_SOURCE, '--allow-partial' => true]);
            self::assertSame(2, $code, $out);
            self::assertStringContainsString('--allow-partial applies to a full sync only', $out);

            // Nothing stored yet: a one-source sync refuses (it would publish part of the set), the status says why.
            [$code, $out] = $this->command('nowo:ai-guard:catalog:sync', ['--source' => self::GPTBOT_SOURCE]);
            self::assertNotSame(0, $code, $out);
            self::assertStringContainsString('SNAPSHOT_EMPTY', $out);
            [$code, $out] = $this->command('nowo:ai-guard:catalog:status');
            self::assertNotSame(0, $code, $out);
            self::assertStringContainsString('generation marker is missing', $out);

            // The full refresh runs on pod A only and writes no local file.
            [$code, $out] = $this->command('nowo:ai-guard:catalog:sync');
            self::assertSame(0, $code, $out);
            self::assertFileDoesNotExist(self::kernelOf($this)->ranges());
            [$code, $out] = $this->command('nowo:ai-guard:catalog:status');
            self::assertSame(0, $code, $out);

            self::assertSame([], $b->current()->sources(), 'pod B checks the generation at most every refresh_seconds');
            $clockB->sleep(6);
            $first = $b->current();
            self::assertArrayHasKey(self::GPTBOT_SOURCE, $first->sources());
            self::assertTrue($first->sources()[self::GPTBOT_SOURCE]->ranges->contains('192.0.2.10'));
            for ($i = 0; $i < 3; ++$i) {
                $clockB->sleep(6);
                self::assertSame($first, $b->current(), 'same generation: the same compiled copy, request after request');
            }

            // The shared pool loses everything (flush, eviction, an outage the adapter reports as misses).
            $filesystem->remove(TestKernel::sharedPoolDirectory());
            $clockB->sleep(61);
            self::assertSame($first, $b->current(), 'pool gone: pod B keeps its last good copy');
            $loggerB = self::get($podB, 'logger', RecordingLogger::class);
            self::assertNotSame([], array_values(array_filter($loggerB->lines, static fn (string $line): bool => str_contains($line, 'missing from the cache pool'))));

            // After the flush pod A refuses the partial writes too (never "empty, so publish one source").
            $this->clock()->sleep(3600);
            [$code, $out] = $this->command('nowo:ai-guard:catalog:sync', ['--source' => self::GPTBOT_SOURCE]);
            self::assertNotSame(0, $code, $out);
            self::assertStringContainsString('SNAPSHOT_EMPTY', $out);

            // A full refresh on pod A reaches pod B on its next check (--allow-partial is harmless here, and warns).
            [$code, $out] = $this->command('nowo:ai-guard:catalog:sync', ['--allow-partial' => true]);
            self::assertSame(0, $code, $out);
            self::assertStringContainsString('one-shot operator action', $out);
            $clockB->sleep(6);
            $second = $b->current();
            self::assertNotSame($first, $second);
            self::assertGreaterThan($first->sources()[self::GPTBOT_SOURCE]->fetchedAt, $second->sources()[self::GPTBOT_SOURCE]->fetchedAt);
        } finally {
            $podB->shutdown();
            $filesystem->remove(TestKernel::sharedPoolDirectory());
        }
    }

    /**
     * The shared-store configuration of both pods (a low-entropy test secret built at runtime).
     *
     * @return array<string, mixed>
     */
    private static function shared(): array
    {
        return ['catalog' => [
            'file'         => __DIR__ . '/../../Fixtures/catalog-shared.json',
            'store'        => 'cache',
            'cache_pool'   => 'test.shared_ranges_pool',
            'cache_secret' => str_repeat('s', 32),
        ]];
    }

    /**
     * A service of a kernel's test container.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function get(TestKernel $kernel, string $id, string $class): object
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $service = $container->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private static function kernelOf(self $test): TestKernel
    {
        self::assertNotNull($test->kernel);

        return $test->kernel;
    }
}
