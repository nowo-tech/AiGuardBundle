<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Appeal;

use DateTimeImmutable;

/**
 * One appeal (`ai_guard_appeal`, 0.2 S4): a visitor who was blocked or challenged asks for a human review of the
 * decision named by its reference. The decision summary (zone, tenant, class, operator, reason, rule, action) is
 * copied from the decision row when it exists (null until then). The appellant is kept only as the keyed hash of
 * the /24 or /48 (`ipPrefixHash` under the monthly key of `keyEpoch`, comparable with the decision's) and as the
 * stable-key HMAC of the same network (`allowKey`, what an approval allows). `message` is plain text (control
 * characters stripped, never HTML); `contactEmail` exists only when `appeals.collect_contact` was on.
 */
final readonly class Appeal
{
    /**
     * @param int $submissions how many submissions were merged into this appeal while it was open (1 for one)
     * @param string|null $resolutionNote the admin's reply, shown to the appellant on the status page
     */
    public function __construct(
        public string $id,
        public string $reference,
        public AppealStatus $status,
        public string $ipPrefixHash,
        public string $keyEpoch,
        public string $allowKey,
        public string $message,
        public DateTimeImmutable $createdAt,
        public ?string $decisionId = null,
        public ?string $zone = null,
        public ?string $tenant = null,
        public ?string $verdictClass = null,
        public ?string $operatorId = null,
        public ?string $reasonCode = null,
        public ?string $ruleRef = null,
        public ?string $action = null,
        public ?string $contactEmail = null,
        public ?string $contactHash = null,
        public int $submissions = 1,
        public ?DateTimeImmutable $resolvedAt = null,
        public ?string $resolvedBy = null,
        public ?string $resolutionNote = null,
        public ?string $allowEntryId = null,
        public int $version = 1,
    ) {
    }

    /**
     * Whether the decision summary was copied from the decision row.
     */
    public function hasDecision(): bool
    {
        return $this->decisionId !== null;
    }
}
