<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\Action;

use function in_array;

/**
 * The challenge settings of a zone that opted in (`zones.<id>.challenge.enabled`, Q-AG2-1): what a request that cannot
 * show the interstitial gets instead (`fallback`: `log` or `block`) and the status of the interstitial (403 or 429,
 * Q-AG2-12: 403 by default).
 */
final readonly class ZoneChallenge
{
    /** Statuses the interstitial may answer with. */
    public const STATUSES = [403, 429];

    /**
     * @throws InvalidValueException on a fallback other than `log` / `block` or a status other than 403 / 429
     */
    public function __construct(public Action $fallback = Action::Log, public int $status = 403)
    {
        if (!in_array($fallback, [Action::Log, Action::Block], true)) {
            throw InvalidValueException::of('challenge fallback');
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw InvalidValueException::of('challenge status');
        }
    }
}
