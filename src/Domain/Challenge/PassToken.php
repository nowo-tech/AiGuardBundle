<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Challenge;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;

use function array_unique;
use function array_values;
use function count;
use function in_array;
use function sort;

/**
 * What a valid challenge pass grants (0.2 S3, Q-AG2-5): the zones the visitor solved a challenge for (at most 16, one
 * cookie covers them all), until `expiresAt` (Unix time), signed with the key `keyId`. The binding to the network
 * prefix and the User-Agent is checked by the codec and is not part of the value.
 */
final readonly class PassToken
{
    /** Most zones one pass covers. */
    public const MAX_ZONES = 16;

    /** @var list<string> */
    public array $zones;

    /**
     * @param list<string> $zones zone ids (sorted, without duplicates)
     *
     * @throws InvalidValueException on an empty or too long zone list, or a malformed zone id
     */
    public function __construct(public string $keyId, array $zones, public int $expiresAt)
    {
        $zones = array_values(array_unique($zones));
        sort($zones);
        if ($zones === [] || count($zones) > self::MAX_ZONES) {
            throw InvalidValueException::of('pass zones');
        }
        foreach ($zones as $zone) {
            new ZoneId($zone);
        }
        $this->zones = $zones;
    }

    /**
     * Whether the pass covers a zone at a time.
     */
    public function covers(string $zone, int $now): bool
    {
        return $now < $this->expiresAt && in_array($zone, $this->zones, true);
    }
}
