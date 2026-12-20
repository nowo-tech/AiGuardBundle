<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Rdns;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Nowo\AiGuardBundle\Application\Rdns\RdnsVerifier;
use Nowo\AiGuardBundle\Domain\Port\RdnsCandidateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\ReverseDnsResolverInterface;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalRdnsCandidateStore;
use Nowo\AiGuardBundle\Infrastructure\Rdns\DnsResolver;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\RdnsVerifyCommand;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\FakeResolver;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

use function array_filter;
use function dirname;
use function fclose;
use function flock;
use function fopen;
use function implode;
use function is_dir;
use function mkdir;
use function str_repeat;
use function str_starts_with;

use const LOCK_EX;
use const LOCK_NB;

/**
 * 0.2.1 S5 through the kernel: a declared claim of an entry without a range feed leaves a candidate after the
 * response (never a lookup on the request), the verify command and the sync check it, the verified address is then a
 * `verified_bot`, the purge clears old candidates; off by default, and it needs the database store.
 */
final class RdnsFlowTest extends KernelTestCase
{
    /** rDNS on with the test resolver and the test catalog. */
    private const RDNS = [
        'catalog' => ['file' => __DIR__ . '/../../Fixtures/catalog-rdns.json', 'formats' => ['prefixes_json', 'cidr_text']],
        'rdns'    => ['enabled' => true, 'resolver' => 'test.resolver'],
    ];

    #[Test]
    public function aClaimIsCheckedAfterTheResponseAndThenVerified(): void
    {
        $this->boot(self::RDNS, ['fake_fetcher' => true]);
        self::assertSame(200, $this->request('/kb/page', 'FinderBot/2.1', '192.0.2.77')->getStatusCode());
        self::assertSame(200, $this->request('/kb/page', 'FinderBot/2.1', '192.0.2.78')->getStatusCode());
        self::assertSame(200, $this->request('/kb/page', 'Mozilla/5.0', '192.0.2.79')->getStatusCode());
        self::assertSame(2, $this->rows('ai_guard_rdns_candidate'));
        self::assertSame([], $this->service('test.resolver', FakeResolver::class)->asked);
        [, $before] = $this->command('nowo:ai-guard:classify', ['--ua' => 'FinderBot/2.1', '--ip' => '192.0.2.77', '--path' => '/kb/page']);
        self::assertStringContainsString('declared_bot', $before);
        self::assertStringContainsString('RDNS_PENDING', $before);

        [$code, $output] = $this->command('nowo:ai-guard:rdns:verify');
        self::assertSame(0, $code);
        self::assertStringContainsString('Reverse DNS: 2 checked, 1 verified, 1 rejected, 0 skipped, 0 expired, 4 DNS queries.', $output);
        self::assertSame(0, $this->rows('ai_guard_rdns_candidate'));
        self::assertSame(1, $this->rows('ai_guard_rdns_negative'));
        $this->clock()->sleep(61);
        [, $after] = $this->command('nowo:ai-guard:classify', ['--ua' => 'FinderBot/2.1', '--ip' => '192.0.2.77', '--path' => '/kb/page']);
        self::assertStringContainsString('verified_bot', $after);
        self::assertStringContainsString('RDNS_VERIFIED:finder.crawler', $after);

        // A negative address is not listed again (ZNW-L4); the sync runs the check unless told not to.
        $this->request('/kb/page', 'FinderBot/2.1', '192.0.2.78');
        self::assertSame(0, $this->rows('ai_guard_rdns_candidate'));
        $this->request('/kb/page', 'FinderBot/2.1', '192.0.2.79');
        foreach ([['--no-rdns' => true], ['--dry-run' => true], ['--source' => 'https://ranges.example.com/lister.txt']] as $input) {
            [, $skipped] = $this->command('nowo:ai-guard:catalog:sync', $input);
            self::assertStringNotContainsString('Reverse DNS', $skipped);
        }
        self::assertSame(1, $this->rows('ai_guard_rdns_candidate'));
        [, $sync] = $this->command('nowo:ai-guard:catalog:sync');
        self::assertStringContainsString('Reverse DNS: 1 checked, 0 verified, 1 rejected, 0 skipped', $sync);
        $this->request('/kb/page', 'FinderBot/2.1', '192.0.2.80');
        self::assertSame(1, $this->rows('ai_guard_rdns_candidate'));

        // Candidates older than the candidate TTL go with the purge, as do expired negatives.
        $this->clock()->sleep(90_000);
        [, $purge] = $this->command('nowo:ai-guard:purge');
        self::assertStringContainsString('Deleted 1 reverse-DNS candidates and 2 expired reverse-DNS negatives.', $purge);
    }

    #[Test]
    public function aSecondRunSkipsWhileTheFirstHoldsTheLock(): void
    {
        $this->boot(self::RDNS, ['fake_fetcher' => true]);
        self::assertNotNull($this->kernel);
        $this->request('/kb/page', 'FinderBot/2.1', '192.0.2.77');
        $path = $this->kernel->ranges() . '.rdns.lock';
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        $held = fopen($path, 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));
        try {
            [$code, $output] = $this->command('nowo:ai-guard:rdns:verify');
            self::assertSame(75, $code);
            self::assertStringContainsString('Reverse DNS: another run holds the lock; this run was skipped.', $output);
            [, $sync] = $this->command('nowo:ai-guard:catalog:sync');
            self::assertStringContainsString('another run holds the lock', $sync);
            self::assertSame(1, $this->rows('ai_guard_rdns_candidate'));
        } finally {
            fclose($held);
        }
        [$code] = $this->command('nowo:ai-guard:rdns:verify');
        self::assertSame(0, $code);
        self::assertSame(0, $this->rows('ai_guard_rdns_candidate'));
    }

    #[Test]
    public function aFailingStoreFailsTheCommandsAndNeverTheRequest(): void
    {
        $this->boot(self::RDNS, ['fake_fetcher' => true]);
        $this->connection()->executeStatement('DROP TABLE nowo_ai_guard_rdns_candidate');
        self::assertSame(200, $this->request('/kb/page', 'FinderBot/2.1', '192.0.2.77')->getStatusCode());
        self::assertStringContainsString('error: AI guard reverse-DNS candidate', implode("\n", $this->logger()->lines));
        foreach (['nowo:ai-guard:rdns:verify', 'nowo:ai-guard:catalog:sync', 'nowo:ai-guard:purge'] as $command) {
            try {
                $this->command($command);
                self::fail($command . ' hid a database error.');
            } catch (TableNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itIsOffByDefaultAndWiresTheBuiltInClientWhenOn(): void
    {
        $this->boot(['catalog' => ['file' => self::RDNS['catalog']['file']]]);
        self::assertFalse($this->container()->has(RdnsVerifier::class));
        self::assertFalse($this->container()->has(RdnsVerifyCommand::class));
        $this->request('/kb/page', 'FinderBot/2.1', '192.0.2.77');
        self::assertSame(0, $this->rows('ai_guard_rdns_candidate'));
        [, $classified] = $this->command('nowo:ai-guard:classify', ['--ua' => 'FinderBot/2.1', '--ip' => '192.0.2.77', '--path' => '/kb/page']);
        self::assertStringNotContainsString('RDNS_PENDING', $classified);

        // Rows left from when the check was on are deleted by the next purge (ZNW-L3).
        self::assertInstanceOf(DbalRdnsCandidateStore::class, $this->container()->get(RdnsCandidateStoreInterface::class));
        $this->connection()->executeStatement("INSERT INTO nowo_ai_guard_rdns_candidate (entry_id, address, network, first_seen) VALUES ('finder.crawler', '192.0.2.77', '192.0.2.0/24', '2026-12-17 09:59:00')");
        $this->connection()->executeStatement("INSERT INTO nowo_ai_guard_rdns_negative (addr_hash, entry_id, expires_at) VALUES ('" . str_repeat('a', 64) . "', 'finder.crawler', '2026-12-17 10:30:00')");
        [, $purge] = $this->command('nowo:ai-guard:purge');
        self::assertStringContainsString('Deleted 1 reverse-DNS candidates and 1 expired reverse-DNS negatives.', $purge);
        self::assertSame(0, $this->rows('ai_guard_rdns_candidate'));
        self::assertSame(0, $this->rows('ai_guard_rdns_negative'));

        $this->boot(['rdns' => ['enabled' => true, 'nameservers' => ['192.0.2.53']]]);
        self::assertInstanceOf(DnsResolver::class, $this->container()->get(ReverseDnsResolverInterface::class));
        self::assertInstanceOf(DbalRdnsCandidateStore::class, $this->container()->get(RdnsCandidateStoreInterface::class));
        self::assertDirectoryExists(dirname(self::RDNS['catalog']['file']));
    }

    #[Test]
    public function withTheCheckOffMissingTablesNeverStopTheOtherPurges(): void
    {
        // A host that upgraded the code before the migration (ZNW-v-L1).
        $this->boot([]);
        $this->connection()->executeStatement('DROP TABLE nowo_ai_guard_rdns_candidate');
        $this->connection()->executeStatement('DROP TABLE nowo_ai_guard_rdns_negative');
        [$code, $purge] = $this->command('nowo:ai-guard:purge');
        self::assertSame(0, $code);
        self::assertStringContainsString('Deleted 0 decisions', $purge);
        self::assertStringNotContainsString('reverse-DNS', $purge);
        $notices = array_filter($this->logger()->lines, static fn (string $line): bool => str_starts_with($line, 'notice: AI guard reverse-DNS table missing'));
        self::assertCount(2, $notices);
    }

    #[Test]
    public function itNeedsTheDatabaseStoreAndValidResolvers(): void
    {
        foreach ([
            [['rdns' => ['enabled' => true], 'decisions' => ['store' => 'none']], 'keep decisions.store: dbal'],
            [['rdns' => ['nameservers' => ['resolver.example']]], 'an IP address, got'],
            [['rdns' => ['nameservers' => ['192.0.2.1', '192.0.2.2', '192.0.2.3', '192.0.2.4']]], 'at most 3 resolvers'],
            [['catalog' => ['formats' => ['yaml']]], 'yaml'],
            [['rdns' => ['max_lookups' => 2]], 'max_lookups'],
        ] as [$config, $message]) {
            try {
                $this->boot($config, [], 'standard', false);
                self::fail('Invalid configuration accepted: ' . $message);
            } catch (InvalidConfigurationException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }
}
