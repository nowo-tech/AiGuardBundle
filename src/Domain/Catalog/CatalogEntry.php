<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

use Nowo\AiGuardBundle\Domain\Model\Purpose;

/**
 * One crawler, fetcher or agent of the catalog (data of `nowo-tech/ai-crawler-catalog`, contract section 5.1).
 */
final readonly class CatalogEntry
{
    /**
     * @param list<string> $uaTokens User-Agent tokens (matched case-insensitively on word boundaries)
     * @param list<string> $robotsTokens robots.txt tokens
     * @param list<RangeSource> $rangeSources vendor ranges files
     * @param list<string> $dnsSuffixes documented reverse DNS suffixes (used from 0.2, asynchronously)
     */
    public function __construct(
        public string $id,
        public string $operatorId,
        public string $operatorGroup,
        public string $product,
        public Purpose $purpose,
        public array $uaTokens,
        public array $robotsTokens,
        public bool $controlToken,
        public string $honoursRobots,
        public array $rangeSources,
        public array $dnsSuffixes,
        public ?string $signatureAgent,
        public string $sourceQuality,
    ) {
    }

    /**
     * Whether the entry publishes ranges 0.1 can read (only then can a claim be verified or found spoofed).
     */
    public function publishesRanges(): bool
    {
        foreach ($this->rangeSources as $source) {
            if ($source->isSupported()) {
                return true;
            }
        }

        return false;
    }
}
