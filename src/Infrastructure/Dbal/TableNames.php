<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Dbal;

/**
 * The bundle's table names with the configured prefix (REQ-ORM-002, default `nowo_`).
 */
final readonly class TableNames
{
    public const DECISION = 'ai_guard_decision';

    public const DAILY_STAT = 'ai_guard_daily_stat';

    public const CATALOG_STATE = 'ai_guard_catalog_state';

    public const ALLOW_ENTRY = 'ai_guard_allow_entry';

    public const APPEAL = 'ai_guard_appeal';

    /**
     * Creates the table names.
     */
    public function __construct(public string $prefix = 'nowo_')
    {
    }

    /**
     * Decision rows.
     */
    public function decision(): string
    {
        return $this->prefix . self::DECISION;
    }

    /**
     * Daily aggregates.
     */
    public function dailyStat(): string
    {
        return $this->prefix . self::DAILY_STAT;
    }

    /**
     * Catalog sync history.
     */
    public function catalogState(): string
    {
        return $this->prefix . self::CATALOG_STATE;
    }

    /**
     * Database allow entries (0.2 S2).
     */
    public function allowEntry(): string
    {
        return $this->prefix . self::ALLOW_ENTRY;
    }

    /**
     * Appeals (0.2 S4).
     */
    public function appeal(): string
    {
        return $this->prefix . self::APPEAL;
    }
}
