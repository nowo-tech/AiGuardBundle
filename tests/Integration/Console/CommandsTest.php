<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Console;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\CommandExit;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\FakeFetcher;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;

/**
 * The console commands on a booted kernel: sync (air-gapped and with a fetcher), import, status, classify, purge.
 */
final class CommandsTest extends KernelTestCase
{
    #[Test]
    public function airGappedHostsImportByHand(): void
    {
        $this->boot(['catalog' => ['outbound' => ['enabled' => false]]], [], 'standard');
        [$code, $out] = $this->command('nowo:ai-guard:catalog:sync');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('OUTBOUND_DISABLED', $out);
        [$code, $out] = $this->command('nowo:ai-guard:catalog:status');
        self::assertSame(1, $code);
        self::assertStringContainsString('degraded', $out);
        $file = (string) tempnam(sys_get_temp_dir(), 'ranges');
        file_put_contents($file, FakeFetcher::body(['192.0.2.0/24']));
        [$code, $out] = $this->command('nowo:ai-guard:catalog:import', ['source' => 'https://openai.com/gptbot.json', 'file' => $file, '--dry-run' => true]);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Dry run', $out);
        [$code, $out] = $this->command('nowo:ai-guard:catalog:import', ['source' => 'https://openai.com/gptbot.json', 'file' => $file]);
        self::assertSame(0, $code, $out);
        self::assertSame(1, $this->rows('ai_guard_catalog_state', "status = 'ok'"));
        file_put_contents($file, FakeFetcher::body(['192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24', '100.64.0.0/16']));
        [$code, $out] = $this->command('nowo:ai-guard:catalog:import', ['source' => 'https://openai.com/gptbot.json', 'file' => $file]);
        self::assertSame(1, $code, 'a vendor expansion beyond max_change_ratio is refused');
        self::assertStringContainsString('RANGES_IMPLAUSIBLE', $out);
        [$code, $out] = $this->command('nowo:ai-guard:catalog:import', ['source' => 'https://openai.com/gptbot.json', 'file' => $file, '--accept-change' => true]);
        self::assertSame(0, $code, $out);
        self::assertSame(2, $this->rows('ai_guard_catalog_state', "status = 'ok'"));
        file_put_contents($file, FakeFetcher::body(['10.0.0.0/7']));
        [$code, $out] = $this->command('nowo:ai-guard:catalog:import', ['source' => 'https://openai.com/gptbot.json', 'file' => $file, '--accept-change' => true]);
        self::assertSame(1, $code, 'the /8 floor still applies');
        self::assertStringContainsString('RANGES_TOO_BROAD', $out);
        file_put_contents($file, FakeFetcher::body(['192.0.2.0/24']));
        [$code, $out] = $this->command('nowo:ai-guard:catalog:import', ['source' => 'https://evil.example/x.json', 'file' => $file]);
        self::assertSame(2, $code);
        self::assertStringContainsString('CATALOG_UNKNOWN_SOURCE', $out);
        [$code] = $this->command('nowo:ai-guard:catalog:import', ['source' => 'https://openai.com/gptbot.json', 'file' => '/nope']);
        self::assertSame(2, $code);
        [$code, $out] = $this->command('nowo:ai-guard:classify', ['--ua' => 'GPTBot/1.3', '--ip' => '192.0.2.8', '--path' => '/kb/a']);
        self::assertSame(0, $code);
        self::assertStringContainsString('verified_bot', $out);
        self::assertStringContainsString('block', $out);
        [, $out] = $this->command('nowo:ai-guard:classify', ['--ua' => 'GPTBot/1.3', '--ip' => '::ffff:192.0.2.8', '--path' => '/%6Bb/a']);
        self::assertStringContainsString('verified_bot', $out, 'encoded path and IPv4-mapped address normalised');
        self::assertStringContainsString('kb (', $out);
        [, $out] = $this->command('nowo:ai-guard:classify', ['--path' => '/other', '--route' => 'other']);
        self::assertStringContainsString('Not classified', $out);
        [$code, $out] = $this->command('nowo:ai-guard:purge');
        self::assertSame(0, $code);
        self::assertStringContainsString('Deleted 0 decisions', $out);
    }

    #[Test]
    public function syncFetchesThroughThePort(): void
    {
        $this->boot([], ['fake_fetcher' => true]);
        $fetcher      = $this->service('test.fetcher', FakeFetcher::class);
        [$code, $out] = $this->command('nowo:ai-guard:catalog:sync', ['--source' => 'https://openai.com/gptbot.json']);
        self::assertSame(0, $code, $out);
        self::assertSame(['https://openai.com/gptbot.json'], $fetcher->fetched);
        [$code, $out] = $this->command('nowo:ai-guard:catalog:sync', ['--source' => 'https://openai.com/searchbot.json']);
        self::assertSame(1, $code);
        self::assertStringContainsString('RANGES_FETCH_FAILED', $out);
        [$code, $out] = $this->command('nowo:ai-guard:catalog:sync', ['--source' => 'https://evil.example/x']);
        self::assertSame(2, $code);
    }

    #[Test]
    public function failuresMapToExitCodes(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), $output = new BufferedOutput());
        self::assertSame(CommandExit::CONFLICT, CommandExit::fail($io, new ConcurrencyConflict(3, TransientFailureKind::Deadlock, null, new RuntimeException('deadlock'))));
        self::assertStringContainsString('CONFLICT_001', $output->fetch());
        self::assertSame(CommandExit::FAILURE, CommandExit::fail($io, new CatalogException('SNAPSHOT_UNWRITABLE', 'x')));
        $this->expectException(RuntimeException::class);
        CommandExit::fail($io, new RuntimeException('bug'));
    }

    #[Test]
    public function statusAndPurgeSurfaceStoreErrors(): void
    {
        $this->boot(['catalog' => ['outbound' => ['enabled' => false]]], ['broken_states' => true]);
        [$code, $out] = $this->command('nowo:ai-guard:catalog:status');
        self::assertSame(1, $code);
        self::assertStringContainsString('STATE_UNREADABLE', $out);
        [$code, $out] = $this->command('nowo:ai-guard:purge');
        self::assertSame(1, $code);
        self::assertStringContainsString('STATE_UNWRITABLE', $out);
        [$code, $out] = $this->command('nowo:ai-guard:catalog:sync');
        self::assertSame(1, $code);
        self::assertStringContainsString('STATE_UNWRITABLE', $out);
        $this->connection()->insert('nowo_ai_guard_catalog_state', ['id' => '00000000-0000-7000-8000-000000000001', 'source_url' => 'u', 'catalog_version' => 'v', 'checked_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'), 'status' => CatalogState::OK, 'prefix_count' => 1]);
        self::assertSame(1, $this->rows('ai_guard_catalog_state'));
    }
}
