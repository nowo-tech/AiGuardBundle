<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

/**
 * An admin approved or rejected an appeal (0.2 S4), dispatched after the commit. Ids and codes only: never the
 * message, the reply or the contact e-mail.
 *
 * @see AiPolicyChanged for the allow entry an approval created
 */
final readonly class AiAppealResolved
{
    /**
     * @param string $status `approved` or `rejected`
     * @param string|null $allowEntryId the allow entry the approval created (null: none)
     */
    public function __construct(public string $appealId, public string $status, public ?string $zone, public ?string $allowEntryId = null)
    {
    }
}
