<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Appeal;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Application\Appeal\AppealReviewer;
use Nowo\AiGuardBundle\Application\Appeal\AppealSubmitter;
use Nowo\AiGuardBundle\Application\DecisionRecordFactory;
use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Application\Policy\PolicyAuditor;
use Nowo\AiGuardBundle\Application\Sampler;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealException;
use Nowo\AiGuardBundle\Domain\Appeal\AppealFilter;
use Nowo\AiGuardBundle\Domain\Appeal\AppealPage;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Appeal\RuleAcceptance;
use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataReport;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataSubject;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAuditSinkInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardPersonalDataInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotWriterInterface;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalAppealStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Infrastructure\Support\StaticConfigProvider;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\PersonalDataCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AppealLinker;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AppealPages;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\ThrowingConfigProvider;
use Nowo\AiGuardBundle\Tests\Support\InMemoryAllowEntries;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\SequenceIds;
use Nowo\AiGuardBundle\Tests\Support\StaticCatalogData;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

use function array_values;
use function str_repeat;

/**
 * Appeal edges outside a kernel (0.2 S4): token shapes and weak secrets, the plain-text rule, settings and listener
 * failures that keep the appeal or the review, a decision reader that fails, the retry after a concurrent first
 * submission, the minimal pages with the appeal link, the rule warning and the console failure path.
 */
final class AppealUnitTest extends TestCase
{
    private const SECRET = 'test-prefix-key-secret-of-32-bytes-or-more';

    #[Test]
    public function tokensAreCheckedByShapeMacAndExpiry(): void
    {
        $keys = new AppealKeys(self::SECRET);
        $link = $keys->linkToken('AAAAAAAAAA', 1000);
        self::assertSame(1000, $keys->linkIssuedAt('AAAAAAAAAA', $link));
        self::assertNull($keys->linkIssuedAt('BBBBBBBBBB', $link), 'bound to the reference');
        foreach (['', '1000', '.' . str_repeat('a', 32), 'x.' . str_repeat('a', 32), '1.2.3', '1000.short', str_repeat('9', 13) . '.' . str_repeat('a', 32)] as $token) {
            self::assertNull($keys->linkIssuedAt('AAAAAAAAAA', $token), $token);
        }
        $form = $keys->formToken('AAAAAAAAAA', 'net', 5000);
        self::assertTrue($keys->formTokenValid('AAAAAAAAAA', 'net', $form, 4000));
        self::assertFalse($keys->formTokenValid('AAAAAAAAAA', 'net', $form, 5001), 'expired');
        self::assertFalse($keys->formTokenValid('AAAAAAAAAA', 'net', $form, 1000), 'too far ahead');
        self::assertFalse($keys->formTokenValid('AAAAAAAAAA', 'other', $form, 4000));
        self::assertNotSame($keys->counterKey('prefix', 'x'), $keys->counterKey('reference', 'x'));

        $weak = new AppealKeys('short');
        $this->expectException(AllowEntryException::class);
        $weak->linkToken('AAAAAAAAAA', 1);
    }

    #[Test]
    public function weakSecretsAreLoggedNotShown(): void
    {
        $logger = new RecordingLogger();
        $clock  = new MockClock(Make::NOW, 'UTC');
        self::assertNull((new AppealLinker(new AppealKeys('short'), $clock, '/a', $logger))->url('AAAAAAAAAA'));
        self::assertNotSame([], $logger->lines);
        $submitter = $this->submitter(new AppealKeys('short'), $logger);
        self::assertFalse($submitter->linkValid(self::ref('AAAAAAAAAA'), '1.' . str_repeat('a', 32)));
        self::assertFalse($submitter->linkValid(self::ref('AAAAAAAAAA'), 42));
        self::assertSame('/a/AAAAAAAAAA/status?t=1.x', (new AppealLinker(new AppealKeys(self::SECRET), $clock, '/a'))->statusUrl('AAAAAAAAAA', '1.x'));
    }

    #[Test]
    public function messagesBecomePlainText(): void
    {
        self::assertSame("a\nb\nc d", AppealSubmitter::plainText("  a\r\nb\rc\td \x00\x1B\u{202E}\u{2066}\u{200F} "));
        self::assertSame('', AppealSubmitter::plainText("\xC3\x28"));
        self::assertTrue((new RuleAcceptance('r', 10, 3))->needsTuning());
        self::assertFalse((new RuleAcceptance('r', 10, 2))->needsTuning());
        self::assertSame(0.0, (new RuleAcceptance(null, 0, 0))->rate());
        self::assertSame([['rule' => '—', 'approved' => 3, 'resolved' => 4, 'percent' => 75.0]], AppealPages::warnings([new RuleAcceptance(null, 4, 3), new RuleAcceptance('ok', 10, 1)]));
    }

    #[Test]
    public function failingSettingsListenersAndReadersKeepTheAppeal(): void
    {
        $logger    = new RecordingLogger();
        $store     = new MemoryAppeals();
        $submitter = $this->submitter(new AppealKeys(self::SECRET), $logger, $store, new FailingReader(), new FailingDispatcher(), true);
        self::assertFalse($submitter->settings()->appealsCollectContact, 'fallback settings');
        $appeal = $submitter->submit(self::ref('AAAAAAAAAA'), 'Hello', 'ada@example.org', '192.0.2.1');
        self::assertNull($appeal->contactEmail, 'no contact while the fallback says off');
        self::assertContains('warning: AI guard appeal decision summary not copied; the admin page resolves it.', $logger->lines);
        self::assertContains('error: AI guard appeal listener failed; the appeal is kept.', $logger->lines);

        $entries  = new InMemoryAllowEntries();
        $snapshot = new class implements AllowSnapshotWriterInterface {
            public function compile(): int
            {
                return 0;
            }
        };
        $auditor = new PolicyAuditor(new class implements AiGuardAuditSinkInterface {
            public function record(AuditEntry $entry): void
            {
            }
        });
        $allow    = new AllowlistManager($entries, $snapshot, new AllowPrefixKey(self::SECRET), new StaticCatalogData(Make::entries()), new SequenceIds(), $auditor, new FailingDispatcher(), new MockClock(Make::NOW, 'UTC'), ['kb'], 30);
        $reviewer = new AppealReviewer($store, new FailingReader(false), $allow, $entries, new DirectWrites(), $auditor, new FailingDispatcher(), new MockClock(Make::NOW, 'UTC'), new ThrowingConfigProvider(), new AiGuardSettings(appealsAllowDays: 45), $logger);
        self::assertSame(30, $reviewer->allowDays(), 'fallback 45, capped by max_days');
        $resolved = $reviewer->reject($appeal, $appeal->version, 'No', new ActorRef('admin'));
        self::assertSame(AppealStatus::Rejected, $resolved->status);
        self::assertContains('error: AI guard appeal listener failed; the review is kept.', $logger->lines);
        try {
            $allow->forAppeal('192.0.2.1', null, null, 'Appeal', 5, new ActorRef('admin'), $appeal->id);
            self::fail('invalid network key expected');
        } catch (AllowEntryException $exception) {
            self::assertSame('value', $exception->field);
        }
    }

    #[Test]
    public function aConcurrentFirstSubmissionIsMergedByASecondUnit(): void
    {
        [$connection] = TestDatabase::fresh();
        $writes       = new class(TestDatabase::writer($connection)) implements WriteRunnerInterface {
            private int $calls = 0;

            public function __construct(private readonly WriteRunnerInterface $inner)
            {
            }

            public function write(callable $work): mixed
            {
                if (++$this->calls === 1) {
                    throw new UniqueConstraintViolationException(new class('duplicate') extends AbstractException { }, null);
                }

                return $this->inner->write($work);
            }
        };
        $store  = new DbalAppealStore($connection, new TableNames(), $writes);
        $appeal = $store->submit(new Appeal('00000000-0000-7000-8000-000000000001', 'AAAAAAAAAA', AppealStatus::Open, str_repeat('a', 32), '202612', str_repeat('c', 64), 'm', new DateTimeImmutable('2026-12-17 10:00:00')));
        self::assertSame(1, $appeal->submissions);
        $connection->close();
    }

    #[Test]
    public function aFailingPortIsReportedByTheCommand(): void
    {
        $port = new class implements AiGuardPersonalDataInterface {
            public function count(PersonalDataSubject $subject): PersonalDataReport
            {
                throw AllowEntryException::weakSecret();
            }

            public function export(PersonalDataSubject $subject): PersonalDataReport
            {
                return new PersonalDataReport([]);
            }

            public function erase(PersonalDataSubject $subject): PersonalDataReport
            {
                return new PersonalDataReport([]);
            }
        };
        $tester = new CommandTester(new PersonalDataCommand($port));
        self::assertSame(1, $tester->execute(['operation' => 'count', '--contact' => 'a@b.example']));
        self::assertStringContainsString('ALLOW_WEAK_SECRET', $tester->getDisplay());
        self::assertSame('stale', AppealException::stale()->reason);
        self::assertSame('full', AppealException::full()->reason);
    }

    /**
     * A submitter over doubles.
     */
    private function submitter(AppealKeys $keys, RecordingLogger $logger, ?AppealStoreInterface $store = null, ?DecisionReaderInterface $reader = null, ?EventDispatcherInterface $events = null, bool $failingConfig = false): AppealSubmitter
    {
        $config = $failingConfig ? new ThrowingConfigProvider() : new StaticConfigProvider(new AiGuardSettings());

        return new AppealSubmitter($store ?? new MemoryAppeals(), $reader ?? new FailingReader(), new DecisionRecordFactory('test-secret', new Sampler()), new AllowPrefixKey(self::SECRET), $keys, new SequenceIds(), $config, $events ?? new FailingDispatcher(), new MockClock(Make::NOW, 'UTC'), logger: $logger);
    }

    /**
     * A reference.
     */
    private static function ref(string $value): DecisionReference
    {
        $reference = DecisionReference::normalize($value);
        self::assertInstanceOf(DecisionReference::class, $reference);

        return $reference;
    }
}

/**
 * An appeal store in memory (one open appeal per reference).
 */
final class MemoryAppeals implements AppealStoreInterface
{
    /** @var array<string, Appeal> */
    public array $rows = [];

    public function submit(Appeal $appeal): Appeal
    {
        return $this->rows[$appeal->id] = $appeal;
    }

    public function attachDecision(string $id, StoredDecision $decision): void
    {
    }

    public function find(string $id): ?Appeal
    {
        return $this->rows[$id] ?? null;
    }

    public function page(AppealFilter $filter, ?DecisionCursor $after, int $limit): AppealPage
    {
        return new AppealPage(array_values($this->rows), null);
    }

    public function countOpen(): int
    {
        return 0;
    }

    public function latestFor(string $reference, string $allowKey): ?Appeal
    {
        return null;
    }

    public function resolve(string $id, int $version, AppealStatus $status, string $actor, string $note, ?string $allowEntryId, DateTimeImmutable $now): Appeal
    {
        $appeal = $this->rows[$id];

        return $this->rows[$id] = new Appeal($appeal->id, $appeal->reference, $status, $appeal->ipPrefixHash, $appeal->keyEpoch, $appeal->allowKey, $appeal->message, $appeal->createdAt, resolvedAt: $now, resolvedBy: $actor, resolutionNote: $note, version: $version + 1);
    }

    public function acceptance(DateTimeImmutable $since): array
    {
        return [];
    }

    public function purge(DateTimeImmutable $before, DateTimeImmutable $now): array
    {
        return ['expired' => 0, 'deleted' => 0];
    }
}

/**
 * A decision reader that fails (or finds nothing).
 */
final readonly class FailingReader implements DecisionReaderInterface
{
    public function __construct(private bool $fail = true)
    {
    }

    public function page(DecisionFilter $filter, ?DecisionCursor $after, int $limit): DecisionPage
    {
        if ($this->fail) {
            throw new RuntimeException('database down');
        }

        return new DecisionPage([], null);
    }

    public function find(string $id): ?StoredDecision
    {
        return null;
    }

    public function aggregates(string $fromDay, string $toDay): array
    {
        return [];
    }
}

/**
 * A dispatcher whose listener fails.
 */
final class FailingDispatcher implements EventDispatcherInterface
{
    public function dispatch(object $event): object
    {
        throw new RuntimeException('listener failed');
    }
}

/**
 * Runs the work at once (no transaction).
 */
final class DirectWrites implements WriteRunnerInterface
{
    public function write(callable $work): mixed
    {
        return $work(1);
    }
}
