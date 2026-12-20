<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Console;

use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Exception\SnapshotException;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotFile;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\CliActor;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\CommandExit;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

use function str_starts_with;

/**
 * The allowlist commands (0.2 S2): add with the form's validator and a `cli:` actor, list, revoke, compile, and
 * their exit codes.
 */
final class AllowlistCommandsTest extends KernelTestCase
{
    #[Test]
    public function entriesAreAddedListedRevokedAndCompiled(): void
    {
        $this->boot([], ['allowlist' => true]);
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:add', ['kind' => 'cidr', 'value' => '192.0.2.9/24', '--reason' => 'Partner', '--days' => '3', '--zone' => 'kb']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Created allow entry', $out);
        [$code] = $this->command('nowo:ai-guard:allowlist:add', ['kind' => 'prefix', 'value' => '198.51.100.4', '--reason' => 'Office', '--tenant' => 'org-1']);
        self::assertSame(0, $code);
        $store = $this->service(AllowEntriesStoreInterface::class, AllowEntriesStoreInterface::class);
        $rows  = $store->page(new AllowEntryFilter(), null, 10, $this->clock()->now())->rows;
        self::assertCount(2, $rows);
        self::assertTrue(str_starts_with($rows[0]->createdBy, 'cli:'));
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:list', ['--kind' => 'prefix']);
        self::assertSame(0, $code);
        self::assertStringContainsString('org-1', $out);
        self::assertStringNotContainsString('198.51.100', $out);
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:list', ['--status' => 'active']);
        self::assertStringContainsString('192.0.2.0/24', $out);
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:compile');
        self::assertSame(0, $code);
        self::assertStringContainsString('Compiled 2 allow entries', $out);
        $cidr         = $rows[0]->kind === AllowEntryKind::Cidr ? $rows[0] : $rows[1];
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:revoke', ['id' => $cidr->id]);
        self::assertSame(0, $code, $out);
        self::assertNotNull($this->kernel);
        self::assertCount(1, (new AllowSnapshotFile($this->kernel->allowlist()))->load()->entries);
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:revoke', ['id' => $cidr->id]);
        self::assertSame(CommandExit::INVALID, $code);
        self::assertStringContainsString('[ALLOW_STALE]', $out);
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:revoke', ['id' => 'missing']);
        self::assertSame(CommandExit::INVALID, $code);
        self::assertStringContainsString('No allow entry', $out);
    }

    #[Test]
    public function invalidInputIsRefused(): void
    {
        $this->boot([], ['allowlist' => true]);
        foreach ([
            ['kind' => 'nope', 'value' => 'x', '--reason' => 'r'],
            ['kind' => 'cidr', 'value' => '192.0.2.0/24'],
            ['kind' => 'cidr', 'value' => '192.0.2.0/24', '--reason' => 'r', '--days' => 'many'],
            ['kind' => 'cidr', 'value' => '192.0.2.0/24', '--reason' => 'r', '--tenant' => 'not a tenant'],
            ['kind' => 'cidr', 'value' => '10.0.0.0/4', '--reason' => 'r'],
            ['kind' => 'cidr', 'value' => '192.0.2.0/24', '--reason' => 'r', '--days' => '400'],
        ] as $input) {
            [$code, $out] = $this->command('nowo:ai-guard:allowlist:add', $input);
            self::assertSame(CommandExit::INVALID, $code, $out);
        }
        [$code] = $this->command('nowo:ai-guard:allowlist:list', ['--status' => 'gone']);
        self::assertSame(CommandExit::INVALID, $code);
        [$code] = $this->command('nowo:ai-guard:allowlist:list', ['--kind' => 'gone']);
        self::assertSame(CommandExit::INVALID, $code);
    }

    #[Test]
    public function aWeakPrefixSecretAndAnUnwritableSnapshotFail(): void
    {
        // an env secret is checked when it is first used
        $this->boot(['allowlist' => ['prefix_key_secret' => '%env(default:test.weak_secret:AI_GUARD_TEST_UNSET_SECRET)%']], ['allowlist' => true]);
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:add', ['kind' => 'prefix', 'value' => '192.0.2.1', '--reason' => 'r']);
        self::assertSame(CommandExit::FAILURE, $code);
        self::assertStringContainsString('[ALLOW_WEAK_SECRET]', $out);
        $this->boot(['allowlist' => ['snapshot_path' => '/proc/nowo-ai-guard/allowlist.json']], ['allowlist' => true]);
        [$code, $out] = $this->command('nowo:ai-guard:allowlist:compile');
        self::assertSame(CommandExit::FAILURE, $code);
        self::assertStringContainsString('ALLOW_SNAPSHOT_UNWRITABLE', $out);
        $io = new SymfonyStyle(new ArrayInput([]), new BufferedOutput());
        self::assertSame(CommandExit::INVALID, CommandExit::fail($io, AllowEntryException::duplicate()));
        self::assertSame(CommandExit::FAILURE, CommandExit::fail($io, new SnapshotException(SnapshotException::UNREADABLE)));
        self::assertMatchesRegularExpression('/^cli:[A-Za-z0-9._@+-]+$/', CliActor::current()->id);
    }
}
