<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Appeal;

use Nowo\AiGuardBundle\Application\DecisionRecordFactory;
use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealException;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Event\AiAppealSubmitted;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataSubject;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function is_string;
use function mb_strlen;
use function preg_replace;
use function str_replace;
use function strlen;
use function trim;

/**
 * The public side of the appeals (0.2 S4, design sections 6 and 7.2): checks the link of the 403 / challenge page
 * (signed, within `retention.decisions_days` of the time it was shown), validates the message (plain text: control
 * and bidirectional-override characters stripped, 1..`appeals.message_max` characters) and the optional contact
 * e-mail (only while `appeals.collect_contact` is on), refuses new appeals above `appeals.max_open`, stores the
 * appellant only as hashes of the /24 or /48 (the decision's monthly hash, the allowlist's stable key), merges a
 * second submission into the appeal open for the reference, then copies the decision summary when the row is there
 * (it may still be on its way through the async transport: the admin page resolves it later) and dispatches
 * `AiAppealSubmitted`. The caller answers the same page whatever happened, so nothing reveals whether a reference
 * exists. Stateless.
 */
final readonly class AppealSubmitter
{
    /** Clock skew accepted on a link token, in seconds. */
    private const SKEW = 300;

    /**
     * @param int $messageMax `appeals.message_max`
     * @param int $maxOpen `appeals.max_open`
     */
    public function __construct(
        private AppealStoreInterface $store,
        private DecisionReaderInterface $decisions,
        private DecisionRecordFactory $hashes,
        private AllowPrefixKey $prefixKeys,
        private AppealKeys $keys,
        private IdGeneratorInterface $ids,
        private AiGuardConfigProviderInterface $config,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private int $messageMax = 1000,
        private int $maxOpen = 1000,
        private AiGuardSettings $fallback = new AiGuardSettings(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The settings in force (the configured values when the provider fails).
     */
    public function settings(): AiGuardSettings
    {
        try {
            return $this->config->settings();
        } catch (Throwable $exception) {
            $this->logger->error('AI guard settings unavailable; the appeal form uses the configured values.', ['exception' => $exception::class]);

            return $this->fallback;
        }
    }

    /**
     * The longest message.
     */
    public function messageMax(): int
    {
        return $this->messageMax;
    }

    /**
     * Whether a link token names the reference and is within the decision retention window.
     */
    public function linkValid(DecisionReference $reference, mixed $token): bool
    {
        if (!is_string($token)) {
            return false;
        }
        try {
            $issuedAt = $this->keys->linkIssuedAt($reference->value, $token);
        } catch (AllowEntryException $exception) {
            $this->logger->error('AI guard appeal links cannot be checked.', ['exception' => $exception::class]);

            return false;
        }
        $now = $this->clock->now()->getTimestamp();

        return $issuedAt !== null && $issuedAt <= $now + self::SKEW && $issuedAt >= $now - $this->settings()->decisionsRetentionDays * 86400;
    }

    /**
     * The stable key of the visitor's network (null for a client without a usable address).
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function networkKey(string $clientIp): ?string
    {
        return $this->prefixKeys->keyOf($clientIp);
    }

    /**
     * Validates and stores an appeal. Validation errors are thrown before anything is written; the store merges a
     * second submission for an open reference.
     *
     * @param string|null $contact the posted contact e-mail (ignored while `appeals.collect_contact` is off)
     *
     * @throws AppealException invalid message or contact, or too many open appeals
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function submit(DecisionReference $reference, string $message, ?string $contact, string $clientIp): Appeal
    {
        // a post far over the cap is refused before it is scanned
        $text = strlen($message) > $this->messageMax * 8 ? '' : self::plainText($message);
        if ($text === '' || mb_strlen($text) > $this->messageMax) {
            throw AppealException::invalid('message');
        }
        $email = null;
        if ($this->settings()->appealsCollectContact && $contact !== null && trim($contact) !== '') {
            $email = PersonalDataSubject::normalizeEmail($contact) ?? throw AppealException::invalid('contact');
        }
        $allowKey = $this->prefixKeys->keyOf($clientIp) ?? throw AppealException::invalid('network');
        if ($this->store->countOpen() >= $this->maxOpen) {
            throw AppealException::full();
        }
        $now    = $this->clock->now();
        $prefix = $this->hashes->prefixHash($clientIp, $now);
        $stored = $this->store->submit(new Appeal(
            $this->ids->rowId(),
            $reference->value,
            AppealStatus::Open,
            $prefix['hash'],
            $prefix['epoch'],
            $allowKey,
            $text,
            $now,
            contactEmail: $email,
            contactHash: $email === null ? null : $this->keys->contactHash($email),
        ));
        $zone = $stored->zone;
        if (!$stored->hasDecision()) {
            $zone = $this->attach($stored, $reference);
        }
        try {
            $this->events->dispatch(new AiAppealSubmitted($stored->id, $stored->reference, $zone, $stored->submissions > 1));
        } catch (Throwable $exception) {
            $this->logger->error('AI guard appeal listener failed; the appeal is kept.', ['exception' => $exception::class]);
        }

        return $stored;
    }

    /**
     * The newest appeal the visitor's network sent for a reference (their status page).
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function statusOf(DecisionReference $reference, string $clientIp): ?Appeal
    {
        $key = $this->prefixKeys->keyOf($clientIp);

        return $key === null ? null : $this->store->latestFor($reference->value, $key);
    }

    /**
     * Copies the summary of the decision row of a reference when it is already written; returns its zone.
     */
    private function attach(Appeal $appeal, DecisionReference $reference): ?string
    {
        try {
            $decision = $this->decisions->page(new DecisionFilter(reference: $reference), null, 1)->rows[0] ?? null;
            if ($decision === null) {
                return null;
            }
            $this->store->attachDecision($appeal->id, $decision);

            return $decision->zone;
        } catch (Throwable $exception) {
            $this->logger->warning('AI guard appeal decision summary not copied; the admin page resolves it.', ['exception' => $exception::class]);

            return null;
        }
    }

    /**
     * A message as plain text: line breaks normalised to `\n`, tabs to spaces, other control characters and
     * bidirectional overrides removed, trimmed. Invalid UTF-8 gives an empty text.
     */
    public static function plainText(string $message): string
    {
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $message);
        $text = preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $text);

        return is_string($text) ? trim($text) : '';
    }
}
