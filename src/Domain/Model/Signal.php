<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function max;
use function min;
use function preg_match;

/**
 * One observation of a detector (contract section 4.1): its kind, a stable code (`UA_TOKEN:GPTBot`,
 * `IP_RANGE:openai.gptbot`, `SHAPE:no_accept_language`), the catalog entry it attributes to, and for evidence a weight
 * (log-likelihood ratio, clamped to -3…+3) and a correlation group (only the strongest signal of a group counts).
 */
final readonly class Signal
{
    /** Largest absolute weight. */
    public const MAX_WEIGHT = 3.0;

    public float $weight;

    /**
     * @param string $detector detector id (`ua_catalog`, `ip_ranges`, `host:<name>`)
     * @param string $code stable code, `[A-Z][A-Z0-9_]*` optionally followed by `:` and a token
     * @param string|null $entryId catalog entry it attributes to
     * @param string|null $group correlation group of evidence; null = its own group (the code)
     *
     * @throws InvalidValueException when the detector or the code is malformed
     */
    public function __construct(
        public string $detector,
        public SignalKind $kind,
        public string $code,
        public ?string $entryId = null,
        float $weight = 0.0,
        public ?string $group = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}(:[a-z0-9_.-]{1,64})?$/D', $detector) !== 1) {
            throw InvalidValueException::of('signal detector');
        }
        if (preg_match('/^[A-Z][A-Z0-9_]{0,31}(:[A-Za-z0-9_.-]{1,80})?$/D', $code) !== 1) {
            throw InvalidValueException::of('signal code');
        }
        $this->weight = max(-self::MAX_WEIGHT, min(self::MAX_WEIGHT, $weight));
    }

    /**
     * The correlation group (the code when none was given).
     */
    public function groupKey(): string
    {
        return $this->group ?? $this->code;
    }
}
