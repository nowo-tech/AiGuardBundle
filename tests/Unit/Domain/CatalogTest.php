<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Tests\Support\Make;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CIDR parsing, range sets, entries and the compiled snapshot.
 */
final class CatalogTest extends TestCase
{
    #[Test]
    public function cidrsAreNormalised(): void
    {
        $v4 = Cidr::parse('192.0.2.77/24');
        self::assertSame('192.0.2.0/24', (string) $v4);
        self::assertFalse($v4->isIpv6());
        self::assertSame(24, $v4->prefix);
        self::assertSame(inet_pton('192.0.2.255'), $v4->end());
        self::assertSame(inet_pton('192.0.2.0'), $v4->start());
        $v6 = Cidr::parse('2001:db8::1/33');
        self::assertSame('2001:db8::/33', (string) $v6);
        self::assertTrue($v6->isIpv6());
        self::assertSame('192.0.2.5/32', (string) Cidr::parse('192.0.2.5'));
        self::assertSame('0.0.0.0/0', (string) Cidr::parse('10.1.2.3/0'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badCidrs(): iterable
    {
        yield 'text' => ['example.com'];
        yield 'prefix too long' => ['192.0.2.0/33'];
        yield 'not an address' => ['999.0.0.1/8'];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('badCidrs')]
    public function badCidrsAreRefused(string $cidr): void
    {
        $this->expectException(InvalidValueException::class);
        Cidr::parse($cidr);
    }

    #[Test]
    public function prefixOfAnAddress(): void
    {
        self::assertSame('192.0.2.0/24', Cidr::prefixOf('192.0.2.200'));
        self::assertSame('2001:db8:1::/48', Cidr::prefixOf('2001:db8:1:2::5'));
        self::assertSame('', Cidr::prefixOf(''));
        self::assertSame('', Cidr::prefixOf('localhost'));
        self::assertSame('', Cidr::prefixOf('1.2.3'));
    }

    #[Test]
    public function ipv4MappedAddressesAreUnmapped(): void
    {
        self::assertSame('192.0.2.10', Cidr::unmap('::ffff:192.0.2.10'));
        self::assertSame('192.0.2.10', Cidr::unmap('::FFFF:c000:020a'));
        self::assertSame('192.0.2.10', Cidr::unmap('192.0.2.10'));
        self::assertSame('2001:db8::1', Cidr::unmap('2001:db8::1'));
        self::assertSame('::1', Cidr::unmap('::1'));
        self::assertSame('nope:', Cidr::unmap('nope:'));
        self::assertSame('192.0.2.0/24', Cidr::prefixOf('::ffff:192.0.2.200'));
        self::assertTrue(IpRangeSet::fromStrings(['192.0.2.0/24'])->contains('::ffff:192.0.2.1'));
        self::assertFalse(IpRangeSet::fromStrings(['192.0.2.0/24'])->contains('::ffff:198.51.100.1'));
    }

    #[Test]
    public function addressSpaceCountsMergedAddresses(): void
    {
        $set = IpRangeSet::fromStrings(['10.0.0.0/24', '10.0.0.0/25', '10.0.1.0/24', '2001:db8::/126']);
        self::assertSame(512.0, $set->addressSpace(false));
        self::assertSame(4.0, $set->addressSpace(true));
        self::assertSame(0.0, (new IpRangeSet([]))->addressSpace(true));
    }

    #[Test]
    public function rangeSetsMergeAndSearch(): void
    {
        $set = IpRangeSet::fromStrings(['10.0.0.0/24', '10.0.1.0/24', '10.0.0.128/25', '10.0.5.0/24', '172.16.0.0/12', '2001:db8::/32', '10.0.0.0/23']);
        self::assertSame(7, $set->count());
        self::assertFalse($set->isEmpty());
        self::assertCount(7, $set->networks());
        foreach (['10.0.0.1', '10.0.1.255', '10.0.5.9', '172.31.255.255', '2001:db8:ffff::1'] as $inside) {
            self::assertTrue($set->contains($inside), $inside);
        }
        foreach (['10.0.2.0', '9.255.255.255', '10.0.4.255', '10.0.6.0', '2001:db9::1', '', 'nope', '172.32.0.0'] as $outside) {
            self::assertFalse($set->contains($outside), $outside);
        }
        $empty = new IpRangeSet([]);
        self::assertTrue($empty->isEmpty());
        self::assertFalse($empty->contains('10.0.0.1'));
    }

    #[Test]
    public function entriesKnowWhetherTheirRangesAreReadable(): void
    {
        [$train, $user, , $scraper] = Make::entries();
        self::assertTrue($train->publishesRanges());
        self::assertFalse($user->publishesRanges());
        self::assertFalse($scraper->publishesRanges());
        self::assertTrue((new RangeSource('https://x', RangeSource::PREFIXES_JSON))->isSupported());
        self::assertFalse((new RangeSource('https://x', RangeSource::SAIL_TOML))->isSupported());
    }

    #[Test]
    public function snapshotMatchesTokensOnWordBoundaries(): void
    {
        $snapshot = Make::snapshot();
        self::assertSame(['acme.trainbot'], $snapshot->matchUserAgent('Mozilla/5.0 (compatible; trainbot/1.2; +https://acme.example)'));
        self::assertSame([], $snapshot->matchUserAgent('Mozilla/5.0 NotATrainBotX'));
        self::assertSame([], $snapshot->matchUserAgent(''));
        self::assertSame(['acme.trainbot', 'finder.searchbot'], $snapshot->matchUserAgent('TrainBot SearchBot TrainBot'));
        self::assertSame('test+1', $snapshot->version);
        self::assertCount(5, $snapshot->entries());
        self::assertNull($snapshot->entry('missing'));
        self::assertSame('acme', $snapshot->entry('acme.trainbot')?->operatorId);
        self::assertTrue($snapshot->rangesOf('acme.trainbot')?->contains('2001:db8:1::9'));
        self::assertNull($snapshot->rangesOf('acme.user'));
        self::assertNull($snapshot->rangesFetchedAt('other.scraper'));
        self::assertEquals(new DateTimeImmutable(Make::NOW), $snapshot->rangesFetchedAt('acme.trainbot'));
        self::assertSame('acme.agent', $snapshot->agentByNetwork('203.0.113.5')?->id);
        self::assertNull($snapshot->agentByNetwork('192.0.2.5'));
        self::assertCount(3, $snapshot->sources());
    }

    #[Test]
    public function snapshotWithoutTokensOrRanges(): void
    {
        $older                    = new DateTimeImmutable('2026-12-01');
        $ranges                   = Make::ranges();
        $entries                  = [Make::entry('a.b', 'a', 'ai', Purpose::Agent, [], [new RangeSource(Make::TRAIN_URL, RangeSource::PREFIXES_JSON), new RangeSource(Make::SEARCH_URL, RangeSource::PREFIXES_JSON)])];
        $ranges[Make::SEARCH_URL] = new SourceRanges($ranges[Make::SEARCH_URL]->source, $ranges[Make::SEARCH_URL]->ranges, $older, 'old');
        $snapshot                 = new CatalogSnapshot('v', new DateTimeImmutable(), $entries, $ranges);
        self::assertSame([], $snapshot->matchUserAgent('TrainBot'));
        self::assertEquals($older, $snapshot->rangesFetchedAt('a.b'));
        self::assertTrue($snapshot->rangesOf('a.b')?->contains('198.51.100.1'));
    }

    #[Test]
    public function catalogStateHoldsAnOutcome(): void
    {
        $state = new CatalogState('https://x', '0.1.0', new DateTimeImmutable(), CatalogState::FAILED, null, 0, 'RANGES_EMPTY');
        self::assertSame('RANGES_EMPTY', $state->errorCode);
        self::assertSame(CatalogState::FAILED, $state->status);
    }
}
