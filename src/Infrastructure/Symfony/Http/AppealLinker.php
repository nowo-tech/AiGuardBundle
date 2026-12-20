<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Http;

use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function rawurlencode;

/**
 * The appeal link of the 403 and challenge pages (0.2 S4): `{appeals.path}/{reference}?t=<token>`, the token signing
 * the reference and the time the page was shown ({@see AppealKeys::linkToken()}), so the form accepts the reference
 * only within the decision retention window. A same-origin path; no host. Stateless.
 */
final readonly class AppealLinker
{
    /**
     * @param string $path `appeals.path`
     */
    public function __construct(private AppealKeys $keys, private ClockInterface $clock, private string $path, private LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * The link of a reference shown now; null when the links cannot be signed (a weak secret, logged).
     */
    public function url(string $reference): ?string
    {
        try {
            $token = $this->keys->linkToken($reference, $this->clock->now()->getTimestamp());
        } catch (AllowEntryException $exception) {
            $this->logger->error('AI guard appeal links cannot be signed.', ['exception' => $exception::class]);

            return null;
        }

        return $this->path . '/' . rawurlencode($reference) . '?t=' . rawurlencode($token);
    }

    /**
     * The status page link of a reference (same token).
     */
    public function statusUrl(string $reference, string $token): string
    {
        return $this->path . '/' . rawurlencode($reference) . '/status?t=' . rawurlencode($token);
    }
}
