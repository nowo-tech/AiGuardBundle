<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Challenge;

use Nowo\AiGuardBundle\Domain\Challenge\PassBinding;
use Nowo\AiGuardBundle\Domain\Challenge\PassToken;
use Nowo\AiGuardBundle\Domain\Event\AiChallengePassed;
use Nowo\AiGuardBundle\Domain\Exception\ChallengeException;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\PassTokenCodecInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_diff;
use function array_slice;
use function array_values;

/**
 * Issues a challenge pass once the proof of work was verified (0.2 S3): one pass for every zone the visitor solved
 * (the zones of a still valid pass of the same network and User-Agent are kept, at most 16), valid for
 * `challenge.pass_ttl` seconds from now (runtime setting; solving again renews it for all its zones). Dispatches
 * {@see AiChallengePassed}. Stateless.
 */
final readonly class PassIssuer
{
    /**
     * @param string $keyId id of the current signing key
     */
    public function __construct(
        private PassTokenCodecInterface $codec,
        private AiGuardConfigProviderInterface $config,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
        private string $keyId,
        private AiGuardSettings $fallback = new AiGuardSettings(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The cookie value and the expiry (Unix time) of the pass.
     *
     * @param string|null $current the pass cookie the request already carries
     *
     * @throws ChallengeException when the pass cannot be bound or the key is weak
     *
     * @return array{0: string, 1: int}
     */
    public function issue(ZoneId $zone, PassBinding $binding, ?string $current): array
    {
        $now = $this->clock->now()->getTimestamp();
        try {
            $ttl = $this->config->settings()->challengePassTtl;
        } catch (Throwable $exception) {
            $this->logger->error('AI guard settings unavailable; using the configured pass lifetime.', ['exception' => $exception::class]);
            $ttl = $this->fallback->challengePassTtl;
        }
        $kept   = $current === null || $current === '' ? null : $this->codec->decode($current, $binding, $now);
        $others = $kept instanceof PassToken ? array_values(array_diff($kept->zones, [$zone->value])) : [];
        $token  = new PassToken($this->keyId, [$zone->value, ...array_slice($others, 0, PassToken::MAX_ZONES - 1)], $now + $ttl);
        $value  = $this->codec->encode($token, $binding);
        try {
            $this->events->dispatch(new AiChallengePassed($zone, $token->expiresAt));
        } catch (Throwable $exception) {
            $this->logger->error('AI guard event listener failed; pass kept.', ['exception' => $exception::class]);
        }

        return [$value, $token->expiresAt];
    }
}
