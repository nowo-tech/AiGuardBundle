<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Admin;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Admin\OverviewReport;
use Nowo\AiGuardBundle\Domain\Decision\DailyAggregate;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReferenceBackfillInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\BackfillReferenceCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\CommandExit;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\ConfigurableAiGuardAccessChecker;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function base64_encode;
use function in_array;
use function rtrim;
use function str_repeat;
use function strtr;

/**
 * Value objects, the overview arithmetic, the checker, the actor resolver, the route loader and the backfill command
 * of the admin UI, without a kernel.
 */
final class AdminUnitTest extends TestCase
{
    #[Test]
    public function referencesAreNormalisedOrRefused(): void
    {
        $id = new DecisionId('019b0000-0000-7000-8000-000000000001');
        self::assertSame($id->reference(), DecisionReference::of($id)->value);
        self::assertSame('7K3M9QX11B', DecisionReference::normalize(' 7k3m9qxilb ')?->value);
        self::assertSame('0000000001', DecisionReference::normalize('oOoOoOoOoL')?->value);
        self::assertNull(DecisionReference::normalize('7K3M9QX2U'));
        self::assertNull(DecisionReference::normalize('7K3M9QX2UB'));
        $this->expectException(InvalidValueException::class);
        new DecisionReference('lowercase0');
    }

    #[Test]
    public function cursorsRoundTripAndRejectAnythingElse(): void
    {
        $cursor = new DecisionCursor('2026-12-17 08:50:00', '019b0000-0000-7000-8000-000000000007');
        $back   = DecisionCursor::fromString($cursor->toString());
        self::assertSame([$cursor->createdAt, $cursor->id], [$back?->createdAt, $back?->id]);
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        foreach ([null, 42, '', str_repeat('A', 129), '***', $encode('2026-12-17 08:50:00|nope'), $encode('2026-13-45 08:50:00|019b0000-0000-7000-8000-000000000007')] as $value) {
            self::assertNull(DecisionCursor::fromString($value));
        }
    }

    #[Test]
    public function actorsAndActions(): void
    {
        $actor = new ActorRef('ada', ['ROLE_ADMIN', 'ROLE_ADMIN', '', 'ROLE_USER']);
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $actor->roles);
        self::assertTrue($actor->holdsAny(['ROLE_ADMIN']));
        self::assertFalse($actor->holdsAny([]));
        foreach (AiGuardAction::cases() as $action) {
            $change = in_array($action, [AiGuardAction::CreateAllowEntry, AiGuardAction::RevokeAllowEntry, AiGuardAction::ChangeZoneMode, AiGuardAction::ChangeSetting, AiGuardAction::DecideAppeal, AiGuardAction::Simulate], true);
            self::assertSame($change ? AiGuardAction::MANAGE : AiGuardAction::ACCESS, $action->level(), $action->value);
        }
        $checker = new ConfigurableAiGuardAccessChecker(['ROLE_ADMIN'], []);
        self::assertTrue($checker->can($actor, AiGuardAction::ViewDecision, new TenantRef('org-1')));
        self::assertFalse((new ConfigurableAiGuardAccessChecker([], []))->can($actor, AiGuardAction::ViewOverview));
        self::assertFalse((new DecisionFilter())->isFiltered());
        self::assertTrue((new DecisionFilter(to: new DateTimeImmutable()))->isFiltered());
        $this->expectException(InvalidValueException::class);
        new ActorRef('two words');
    }

    #[Test]
    public function theActorResolverReadsTheTokenOnEveryCall(): void
    {
        $tokens   = new TokenStorage();
        $resolver = new SecurityActorResolver($tokens);
        self::assertNull($resolver->current());
        self::assertNull((new SecurityActorResolver())->current());
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('ada', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']));
        self::assertSame(['ROLE_ADMIN'], (new SecurityActorResolver($tokens))->current()?->roles);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('a b', null), 'main'));
        self::assertNull($resolver->current());
    }

    #[Test]
    public function theOverviewSplitsWouldActions(): void
    {
        $reader = new class implements DecisionReaderInterface {
            public function page(DecisionFilter $filter, ?DecisionCursor $after, int $limit): DecisionPage
            {
                return new DecisionPage([]);
            }

            public function find(string $id): ?StoredDecision
            {
                return null;
            }

            public function aggregates(string $fromDay, string $toDay): array
            {
                return [
                    new DailyAggregate('kb', '', 'suspected_automation', '', 'unknown', 'log', 'challenge', 2),
                    new DailyAggregate('kb', '', 'declared_bot', 'acme', 'training', 'log', 'throttle', 3),
                    new DailyAggregate('kb', '', 'declared_bot', 'acme', 'training', 'block', 'block', 4),
                ];
            }
        };
        $overview = (new OverviewReport($reader, new MockClock('2026-12-17 10:00:00')))->build();
        self::assertSame('2026-12-17', $overview->today);
        self::assertSame([7 => 9, 30 => 9], $overview->hits);
        self::assertSame([7 => 2, 30 => 2], $overview->wouldChallenge);
        self::assertSame([7 => 0, 30 => 0], $overview->wouldBlock);
        self::assertSame([7 => 4, 30 => 4], $overview->blocked);
        self::assertSame([['operator' => 'acme', 'hits_7' => 7, 'hits_30' => 7]], $overview->topOperators);
        self::assertSame('block', $overview->breakdown[0]['action']);
    }

    #[Test]
    public function theRouteLoaderAnswersItsTypeOnly(): void
    {
        $loader = new AiGuardRouteLoader();
        self::assertTrue($loader->supports('.', AiGuardRouteLoader::TYPE));
        self::assertFalse($loader->supports('.', 'yaml'));
        self::assertCount(0, $loader->load('.'));
        self::assertCount(9, (new AiGuardRouteLoader('/x'))->load('.'));
        self::assertCount(12, (new AiGuardRouteLoader('/x', null, true))->load('.'));
    }

    #[Test]
    public function aLockConflictDuringTheBackfillIsReported(): void
    {
        $backfill = new class implements DecisionReferenceBackfillInterface {
            public function backfillReferences(int $chunk = 1000, string $afterId = ''): ?string
            {
                throw new ConcurrencyConflict(3, TransientFailureKind::Deadlock, null, new RuntimeException('deadlock'));
            }

            public function missingReferences(): int
            {
                return 1;
            }
        };
        $tester = new CommandTester(new BackfillReferenceCommand($backfill));
        self::assertSame(CommandExit::CONFLICT, $tester->execute([]));
        self::assertStringContainsString('CONFLICT_001', $tester->getDisplay());
    }
}
