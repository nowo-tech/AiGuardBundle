<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use DateTimeImmutable;

use function array_slice;
use function array_values;

/**
 * Who this is, for what purpose, how sure, and why (contract section 4.5). Stored on the request (attribute
 * `_nowo_ai_guard_verdict`) for the host and other listeners; never in a service.
 */
final readonly class Verdict
{
    /** Most evidence codes kept. */
    public const MAX_EVIDENCE = 16;

    /** @var list<string> */
    public array $evidence;

    /**
     * @param string|null $entryId catalog entry (`openai.gptbot`)
     * @param string|null $operatorId catalog operator (`openai`)
     * @param string|null $operatorGroup operator group (`ai`, `search_engine`, `archive`)
     * @param list<string> $evidence codes of the signals that led here (at most 16)
     * @param string $catalogVersion version of the catalog snapshot used
     */
    public function __construct(
        public VerdictClass $class,
        public ?string $entryId,
        public ?string $operatorId,
        public ?string $operatorGroup,
        public Purpose $purpose,
        public Confidence $confidence,
        array $evidence,
        public Stage $stage,
        public string $catalogVersion,
        public DateTimeImmutable $decidedAt,
    ) {
        $this->evidence = array_values(array_slice($evidence, 0, self::MAX_EVIDENCE));
    }

    /**
     * Whether the identity is a fact.
     */
    public function isVerified(): bool
    {
        return $this->class->isVerified();
    }
}
