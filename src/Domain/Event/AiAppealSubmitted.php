<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

/**
 * An appeal was received (0.2 S4), dispatched after the write: the host notifies its instance admins from it
 * (QB-AG-5). Ids and codes only: never the message, the contact e-mail or an address. `merged` is true when the
 * submission joined an appeal already open for the same reference.
 */
final readonly class AiAppealSubmitted
{
    /**
     * @param string|null $zone the zone of the decision (null while the decision row is not written yet)
     */
    public function __construct(public string $appealId, public string $reference, public ?string $zone, public bool $merged = false)
    {
    }
}
