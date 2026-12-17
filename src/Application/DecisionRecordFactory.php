<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application;

use DateTimeZone;
use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;

use function hash_hmac;
use function in_array;
use function mb_strcut;
use function substr;

/**
 * Minimises a decision before it is written (contract section 13.2): the client address becomes a keyed hash of its
 * /24 (IPv4) or /48 (IPv6) network under a monthly key (`HMAC(HMAC(secret, epoch), prefix)`, epoch `YYYYMM` in the
 * row), so rows cannot be linked across months; the User-Agent is hashed with the same monthly key and only bot classes keep a 256-byte excerpt;
 * no raw address is ever stored.
 */
final readonly class DecisionRecordFactory
{
    /** Domain-separation label of the monthly key. */
    private const KEY_LABEL = 'nowo-ai-guard/ip-prefix/v1/';

    /** Classes whose User-Agent excerpt may be kept. */
    private const BOT_CLASSES = [VerdictClass::VerifiedBot, VerdictClass::SpoofedBot, VerdictClass::DeclaredBot, VerdictClass::VerifiedAgent, VerdictClass::AttributedAgent];

    /** Longest User-Agent excerpt. */
    private const EXCERPT_BYTES = 256;

    /**
     * @param string $secret keying secret (env-only; default derived from the kernel secret)
     * @param bool $storeUaExcerpt keep a User-Agent excerpt for bot classes
     *
     * @throws InvalidValueException when the secret is empty
     */
    public function __construct(private string $secret, private Sampler $sampler, private bool $storeUaExcerpt = true)
    {
        if ($secret === '') {
            throw InvalidValueException::of('IP hash secret');
        }
    }

    /**
     * The record of a decision.
     *
     * @param float $sampleRate share of `allow` decisions stored as rows
     */
    public function build(Decision $decision, RequestFacts $facts, float $sampleRate): DecisionRecord
    {
        $verdict = $decision->verdict;
        $epoch   = $verdict->decidedAt->setTimezone(new DateTimeZone('UTC'))->format('Ym');
        $key     = hash_hmac('sha256', self::KEY_LABEL . $epoch, $this->secret, true);
        $bot     = in_array($verdict->class, self::BOT_CLASSES, true);

        return new DecisionRecord(
            $decision->id->value,
            $verdict->decidedAt,
            $decision->zone->value,
            $facts->tenant?->value,
            $verdict->class->value,
            $verdict->entryId,
            $verdict->operatorId,
            $verdict->purpose->value,
            $verdict->confidence->band->value,
            $decision->action->value,
            $decision->wouldAction->value,
            $decision->reason->value,
            $decision->ruleRef,
            $verdict->evidence,
            substr(hash_hmac('sha256', Cidr::prefixOf($facts->clientIp), $key), 0, 32),
            $epoch,
            hash_hmac('sha256', 'ua:' . $facts->userAgent, $key),
            $bot && $this->storeUaExcerpt && $facts->userAgent !== '' ? mb_strcut($facts->userAgent, 0, self::EXCERPT_BYTES, 'UTF-8') : null,
            $facts->routeName,
            $facts->correlationId,
            $verdict->catalogVersion,
            $decision->isNotable() || $this->sampler->hit($sampleRate),
        );
    }
}
