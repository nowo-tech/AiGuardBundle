<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Policy;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\AiGuardSettingValidator;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingSettingsWriter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshotEntry;
use Nowo\AiGuardBundle\Domain\Exception\SettingException;
use Nowo\AiGuardBundle\Domain\Exception\SnapshotException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotFile;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotWriter;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\CompiledAllowSnapshotProvider;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Support\InMemoryAllowEntries;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\RuntimeSettingContract\Contract\Exception\InvalidRuntimeSettingValue;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingDefinition;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingId;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingRegistry;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingSource;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingType;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingUpdater;
use Nowo\RuntimeSettingContract\Contract\RuntimeValueFingerprinter;
use Nowo\RuntimeSettingContract\Contract\RuntimeValueSourceInterface;
use Nowo\RuntimeSettingContract\Contract\StoredRuntimeValue;
use Nowo\RuntimeSettingContract\Contract\Validator\Unbounded;
use Nowo\RuntimeSettingContract\InMemory\InMemoryRuntimeSettingStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

use function chmod;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function fileperms;
use function json_encode;
use function strlen;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

/**
 * The allowlist snapshot (atomic file, compile under the node lock, stamp-checked reader that keeps the previous
 * snapshot on a broken file), the runtime setting validators and the runtime-setting bridges (provider, writer).
 */
final class PolicyInfrastructureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/nowo-ai-guard-allow-' . uniqid();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[Test]
    public function theSnapshotIsCompiledAtomicallyAndOnlyWhenItChanged(): void
    {
        $clock = new MockClock(Make::NOW, 'UTC');
        $store = new InMemoryAllowEntries();
        $file  = new AllowSnapshotFile($this->dir . '/sub/allowlist.json');
        self::assertNull($file->stamp());
        self::assertSame([], $file->load()->entries);
        $writer = new AllowSnapshotWriter($store, $file, $clock);
        self::assertSame(0, $writer->compile());
        self::assertNotNull($file->stamp());
        $store->create(self::entry('e1', '192.0.2.0/24', $clock->now()->modify('+1 day')), $clock->now());
        $store->create(self::entry('e2', '198.51.100.0/24', $clock->now()->modify('+1 hour')), $clock->now());
        self::assertSame(2, $writer->compile());
        $stamp    = $file->stamp();
        $snapshot = $file->load();
        self::assertCount(2, $snapshot->entries);
        self::assertSame(AllowSnapshotFile::versionOf($snapshot->entries), $snapshot->version);
        self::assertSame(2, $writer->compile());
        self::assertSame($stamp, $file->stamp(), 'an unchanged list is not rewritten');
        $clock->sleep(7200);
        self::assertSame(1, $writer->compile(), 'expired entries leave the snapshot');
        self::assertSame(['e1'], array_map(static fn (AllowSnapshotEntry $entry): string => $entry->id, array_values($file->load()->entries)));
        file_put_contents($this->dir . '/sub/allowlist.json', 'garbage');
        self::assertSame(1, $writer->compile(), 'a broken file is replaced');
        self::assertCount(1, $file->load()->entries);
    }

    #[Test]
    public function aBrokenSnapshotIsRefused(): void
    {
        $path = $this->dir . '/allowlist.json';
        $file = new AllowSnapshotFile($path);
        (new Filesystem())->mkdir($this->dir);
        foreach ([
            'not json',
            json_encode(['format' => 2, 'version' => 'v', 'entries' => []]),
            json_encode(['format' => 1, 'version' => 'v', 'entries' => [['id' => 'e', 'kind' => 'nope', 'value' => 'v', 'expires_at' => 1]]]),
            json_encode(['format' => 1, 'version' => 'v', 'entries' => [['id' => 'e', 'kind' => 'cidr', 'value' => 'v', 'zone' => 3, 'expires_at' => 1]]]),
            json_encode(['format' => 1, 'version' => 'v', 'entries' => [['id' => 'e', 'kind' => 'cidr', 'value' => 'v', 'tenant' => [], 'expires_at' => 1]]]),
            json_encode(['format' => 1, 'version' => 'v', 'entries' => ['row']]),
        ] as $body) {
            file_put_contents($path, (string) $body);
            try {
                $file->load();
                self::fail('unreadable expected: ' . $body);
            } catch (SnapshotException $exception) {
                self::assertSame(SnapshotException::UNREADABLE, $exception->errorCode());
            }
        }
        file_put_contents($path, (string) json_encode(['format' => 1, 'version' => 'v', 'entries' => [['id' => 'e', 'kind' => 'cidr', 'value' => '192.0.2.0/24', 'zone' => 'kb', 'tenant' => 'org-1', 'expires_at' => 5]]]));
        self::assertSame('org-1', $file->load()->entries[0]->tenant);
    }

    #[Test]
    public function anUnwritableDirectoryIsReported(): void
    {
        (new Filesystem())->mkdir($this->dir);
        file_put_contents($this->dir . '/file', 'x');
        $file = new AllowSnapshotFile($this->dir . '/file/allowlist.json');
        (new Filesystem())->mkdir($this->dir . '/locked/allowlist.json.lock');
        $locked = new AllowSnapshotFile($this->dir . '/locked/allowlist.json');
        foreach ([static fn () => $file->save([]), static fn (): mixed => $file->exclusive(static fn (): int => 1), static fn (): mixed => $locked->exclusive(static fn (): int => 1)] as $call) {
            try {
                $call();
                self::fail('unwritable expected');
            } catch (SnapshotException $exception) {
                self::assertSame(SnapshotException::UNWRITABLE, $exception->errorCode());
            }
        }
        (new Filesystem())->mkdir($this->dir . '/ro');
        chmod($this->dir . '/ro', 0o500);
        $readOnly = new AllowSnapshotFile($this->dir . '/ro/allowlist.json');
        try {
            $readOnly->save([]);
            self::assertSame(0, posix_geteuid(), 'only root may write here');
        } catch (SnapshotException $exception) {
            self::assertSame(SnapshotException::UNWRITABLE, $exception->errorCode());
        } finally {
            chmod($this->dir . '/ro', 0o700);
        }
    }

    #[Test]
    public function theReaderPicksUpANewFileAfterTheRefreshAndKeepsTheLastGoodOne(): void
    {
        $clock    = new MockClock(Make::NOW, 'UTC');
        $logger   = new RecordingLogger();
        $file     = new AllowSnapshotFile($this->dir . '/allowlist.json');
        $provider = new CompiledAllowSnapshotProvider($file, $clock, 5, $logger);
        self::assertSame([], $provider->current()->entries);
        $file->save([new AllowSnapshotEntry('e1', AllowEntryKind::Cidr, '192.0.2.0/24', null, null, 2_000_000_000)]);
        self::assertSame([], $provider->current()->entries, 'within the refresh time');
        $clock->sleep(5);
        self::assertCount(1, $provider->current()->entries);
        $clock->sleep(5);
        self::assertCount(1, $provider->current()->entries, 'same stamp: same snapshot');
        file_put_contents($this->dir . '/allowlist.json', 'broken');
        $clock->sleep(5);
        self::assertCount(1, $provider->current()->entries, 'the previous snapshot is kept');
        self::assertContains('error: AI guard allowlist snapshot unreadable; keeping the previous one.', $logger->lines);
        $fresh = new CompiledAllowSnapshotProvider($file, $clock);
        self::assertSame([], $fresh->current()->entries, 'nothing before: empty');
    }

    #[Test]
    public function theReaderReadsTheFileAgainEveryMinuteWhateverTheStamp(): void
    {
        // ZNS-L3: version 3 can reuse the inode, mtime second and size of version 1 (same stamp)
        $clock    = new MockClock(Make::NOW, 'UTC');
        $path     = $this->dir . '/allowlist.json';
        $file     = new AllowSnapshotFile($path);
        $provider = new CompiledAllowSnapshotProvider($file, $clock, 5);
        $file->save([new AllowSnapshotEntry('e1', AllowEntryKind::Cidr, '192.0.2.0/24', null, null, 2_000_000_000)]);
        self::assertSame(AllowSnapshotFile::MODE, fileperms($path) & 0o777, 'ZNS-I4: 0640 whatever the umask');
        $first = $provider->current();
        self::assertSame('e1', $first->entries[0]->id ?? null);
        $stamp = $file->stamp();
        $mtime = filemtime($path);
        $body  = (string) file_get_contents($path);
        $other = new AllowSnapshotFile($this->dir . '/other.json');
        $other->save([new AllowSnapshotEntry('e2', AllowEntryKind::Cidr, '192.0.2.0/24', null, null, 2_000_000_000)]);
        $next = (string) file_get_contents($this->dir . '/other.json');
        self::assertSame(strlen($body), strlen($next));
        file_put_contents($path, $next);
        touch($path, (int) $mtime);
        self::assertSame($stamp, $file->stamp(), 'same inode, mtime and size');
        $clock->sleep(5);
        self::assertSame($first, $provider->current(), 'same stamp within the reload interval');
        $clock->sleep(CompiledAllowSnapshotProvider::RELOAD_SECONDS - 5);
        $second = $provider->current();
        self::assertSame('e2', $second->entries[0]->id ?? null, 'the revoked entry is gone after at most a minute');
        $clock->sleep(CompiledAllowSnapshotProvider::RELOAD_SECONDS);
        self::assertSame($second, $provider->current(), 'read again, same version: the same snapshot');
    }

    #[Test]
    public function validatorsAcceptOnlyValidValues(): void
    {
        $mode = new AiGuardSettingValidator(AiGuardSettingValidator::MODE);
        self::assertSame('enforce', $mode->validate('enforce'));
        $zones = new AiGuardSettingValidator(AiGuardSettingValidator::ZONE_MODES, ['kb', 'api']);
        self::assertSame('{"api":"off","kb":"enforce"}', $zones->validate('{"kb":"enforce","api":"off"}'));
        self::assertSame('{}', $zones->validate('{}'));
        self::assertSame('{}', $zones->validate('[]'));
        $rate = new AiGuardSettingValidator(AiGuardSettingValidator::RATE);
        self::assertSame(0.5, $rate->validate(0.5));
        self::assertSame(1.0, $rate->validate(1));
        $days = new AiGuardSettingValidator(AiGuardSettingValidator::DAYS, [], 1, 10);
        self::assertSame(10, $days->validate(10));
        foreach ([[$mode, 'loud'], [$mode, 3], [$zones, 'not json'], [$zones, '["kb"]'], [$zones, '{"nope":"off"}'], [$zones, '{"kb":"loud"}'], [$zones, '{"kb":1}'], [$zones, 3], [$rate, 1.5], [$rate, 'x'], [$days, 11], [$days, 0], [$days, '5']] as [$validator, $value]) {
            try {
                $validator->validate($value);
                self::fail('refused expected');
            } catch (InvalidRuntimeSettingValue) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function theRuntimeBridgesReadAndWriteThroughTheContract(): void
    {
        $clock       = new MockClock(Make::NOW, 'UTC');
        $store       = new InMemoryRuntimeSettingStore($clock);
        $definitions = [
            'mode'                         => new RuntimeSettingDefinition('ai_guard.mode', RuntimeSettingType::String, RuntimeSettingSource::DbThenEnv, validator: new AiGuardSettingValidator(AiGuardSettingValidator::MODE), configured: 'observe'),
            'zone_modes'                   => new RuntimeSettingDefinition('ai_guard.zone_modes', RuntimeSettingType::String, RuntimeSettingSource::DbThenEnv, validator: new AiGuardSettingValidator(AiGuardSettingValidator::ZONE_MODES, ['kb']), configured: '{}'),
            'decisions.sample_rate'        => new RuntimeSettingDefinition('ai_guard.decisions.sample_rate', RuntimeSettingType::Float, RuntimeSettingSource::DbThenEnv, validator: new AiGuardSettingValidator(AiGuardSettingValidator::RATE), configured: 0.0),
            'retention.decisions_days'     => new RuntimeSettingDefinition('ai_guard.retention.decisions_days', RuntimeSettingType::Int, RuntimeSettingSource::DbThenEnv, validator: new AiGuardSettingValidator(AiGuardSettingValidator::DAYS), configured: 30),
            'retention.allow_entries_days' => new RuntimeSettingDefinition('ai_guard.retention.allow_entries_days', RuntimeSettingType::Int, RuntimeSettingSource::Env, configured: 90),
        ];
        $resolver   = new RuntimeSettingResolver($store, null, $clock, 0);
        $updater    = new RuntimeSettingUpdater(new RuntimeSettingRegistry($definitions), $store, $resolver, new RuntimeValueFingerprinter('a-fingerprint-key-for-tests'), null, $clock);
        $configured = new AiGuardSettings(Mode::Observe, [], 0.0, 0.01, 30, 400, 90);
        $provider   = new RuntimeSettingConfigProvider($resolver, $definitions, $configured);
        $writer     = new RuntimeSettingSettingsWriter($updater, $definitions);
        self::assertSame(Mode::Observe, $provider->settings()->mode);
        self::assertTrue($writer->writable('mode'));
        self::assertFalse($writer->writable('retention.allow_entries_days'));
        self::assertFalse($writer->writable('unknown'));
        $writer->write('mode', 'enforce', new ActorRef('admin'));
        $writer->write('zone_modes', '{"kb":"off"}', new ActorRef('Jane|Doe'));
        $writer->write('decisions.sample_rate', '0.25', new ActorRef('cli:root'));
        $writer->write('retention.decisions_days', '12', new ActorRef('admin'));
        $settings = (new RuntimeSettingConfigProvider(new RuntimeSettingResolver($store, null, $clock, 0), $definitions, $configured))->settings();
        self::assertSame(Mode::Enforce, $settings->mode);
        self::assertSame(['kb' => Mode::Off], $settings->zoneModes);
        self::assertSame(0.25, $settings->sampleRate);
        self::assertSame(12, $settings->decisionsRetentionDays);
        self::assertSame(90, $settings->allowEntriesRetentionDays);
        self::assertSame(0.01, $settings->eventSampleRate, 'no definition: configured');
        foreach ([['mode', 'loud', 'invalid'], ['retention.allow_entries_days', '5', 'read_only'], ['unknown', '5', 'read_only']] as [$key, $value, $reason]) {
            try {
                $writer->write($key, $value, new ActorRef('admin'));
                self::fail('refused expected');
            } catch (SettingException $exception) {
                self::assertSame($reason, $exception->reason);
            }
        }
        // a definition the registry does not know: the contract refuses, the page shows it as read-only
        $unknown = ['mode' => new RuntimeSettingDefinition('ai_guard.unknown', RuntimeSettingType::String, RuntimeSettingSource::DbThenEnv, validator: new Unbounded())];
        try {
            (new RuntimeSettingSettingsWriter($updater, $unknown))->write('mode', 'off', new ActorRef('admin'));
            self::fail('refused expected');
        } catch (SettingException $exception) {
            self::assertSame('read_only', $exception->reason);
        }
        self::assertSame('user:admin', RuntimeSettingSettingsWriter::actor(new ActorRef('admin')));
        self::assertSame('cli:root', RuntimeSettingSettingsWriter::actor(new ActorRef('cli:root')));
        self::assertSame('user:Jane_Doe', RuntimeSettingSettingsWriter::actor(new ActorRef('Jane|Doe')));
    }

    #[Test]
    public function aRetentionThatCannotBeReadIsRefusedAndTheOthersAreUsed(): void
    {
        $source = new class implements RuntimeValueSourceInterface {
            public function namespaceVersion(string $namespace): string
            {
                return '1';
            }

            public function read(RuntimeSettingId $id): StoredRuntimeValue
            {
                return $id->toString() === 'ai_guard.retention.decisions_days' ? throw new RuntimeException('down') : new StoredRuntimeValue('50');
            }
        };
        $definitions = [];
        foreach (['retention.decisions_days', 'retention.aggregates_days'] as $key) {
            $definitions[$key] = new RuntimeSettingDefinition('ai_guard.' . $key, RuntimeSettingType::Int, RuntimeSettingSource::Db, validator: new AiGuardSettingValidator(AiGuardSettingValidator::DAYS), configured: 20, default: 20);
        }
        $settings = (new RuntimeSettingConfigProvider(new RuntimeSettingResolver($source, null, new MockClock(Make::NOW, 'UTC'), 0), $definitions, new AiGuardSettings(decisionsRetentionDays: 20)))->settings();
        self::assertSame(['retention.decisions_days'], $settings->refusedRetention);
        self::assertSame(20, $settings->decisionsRetentionDays);
        self::assertSame(50, $settings->aggregatesRetentionDays);
    }

    #[Test]
    public function aBrokenZoneModeValueKeepsTheConfiguredMap(): void
    {
        $clock       = new MockClock(Make::NOW, 'UTC');
        $store       = new InMemoryRuntimeSettingStore($clock);
        $definitions = ['zone_modes' => new RuntimeSettingDefinition('ai_guard.zone_modes', RuntimeSettingType::String, RuntimeSettingSource::DbThenEnv, validator: new Unbounded(), configured: 'not json')];
        $configured  = new AiGuardSettings(Mode::Observe, ['kb' => Mode::Enforce]);
        self::assertSame(['kb' => Mode::Enforce], (new RuntimeSettingConfigProvider(new RuntimeSettingResolver($store, null, $clock, 0), $definitions, $configured))->settings()->zoneModes);
        $definitions = ['zone_modes' => new RuntimeSettingDefinition('ai_guard.zone_modes', RuntimeSettingType::String, RuntimeSettingSource::DbThenEnv, validator: new Unbounded(), configured: '"text"')];
        self::assertSame(['kb' => Mode::Enforce], (new RuntimeSettingConfigProvider(new RuntimeSettingResolver($store, null, $clock, 0), $definitions, $configured))->settings()->zoneModes);
        $definitions = ['zone_modes' => new RuntimeSettingDefinition('ai_guard.zone_modes', RuntimeSettingType::String, RuntimeSettingSource::DbThenEnv, validator: new Unbounded(), configured: '{"kb":"loud","api":"off"}')];
        self::assertSame(['api' => Mode::Off], (new RuntimeSettingConfigProvider(new RuntimeSettingResolver($store, null, $clock, 0), $definitions, $configured))->settings()->zoneModes);
    }

    private static function entry(string $id, string $value, DateTimeImmutable $expires): AllowEntry
    {
        $now = new DateTimeImmutable(Make::NOW);

        return new AllowEntry($id, AllowEntryKind::Cidr, $value, null, null, 'r', AllowEntrySource::Manual, null, 'admin', $now, $expires);
    }
}
