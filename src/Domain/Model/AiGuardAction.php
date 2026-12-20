<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * What an admin may do in the AI Guard pages (house access pattern, contract section 5.3). Every action needs
 * `security.access_roles` (view) or `security.manage_roles` (change); 0.2 S1 ships the read-only pages.
 */
enum AiGuardAction: string
{
    /** The overview (aggregates, catalog health). */
    case ViewOverview = 'overview.view';

    /** The decision list and the search by reference. */
    case ViewDecisions = 'decisions.view';

    /** One decision (per-record check with the decision's tenant). */
    case ViewDecision = 'decision.view';

    /** The catalog status. */
    case ViewCatalog = 'catalog.view';

    /** Access level of view actions (`security.access_roles`). */
    public const ACCESS = 'access';

    /** Access level of change actions (`security.manage_roles`). */
    public const MANAGE = 'manage';

    /**
     * The role list the action needs: `access` or `manage`.
     *
     * @return self::ACCESS|self::MANAGE
     */
    public function level(): string
    {
        return match ($this) {
            self::ViewOverview, self::ViewDecisions, self::ViewDecision, self::ViewCatalog => self::ACCESS,
        };
    }
}
