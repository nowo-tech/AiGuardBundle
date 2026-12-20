<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * What an admin may do in the AI Guard pages (house access pattern, contract section 5.3). Every action needs
 * `security.access_roles` (view) or `security.manage_roles` (change); 0.2 S1 ships the read-only pages, S2 the policy
 * changes (allow entries, zone modes, runtime settings), S4 the appeal queue and its review, 0.2.1 the simulator (a
 * manage action: it shows how every rule treats any request).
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

    /** The zones and their modes. */
    case ViewZones = 'zones.view';

    /** The allow entry list. */
    case ViewAllowlist = 'allowlist.view';

    /** The runtime settings. */
    case ViewSettings = 'settings.view';

    /** Create an allow entry (per-record check with the entry's tenant). */
    case CreateAllowEntry = 'allow_entry.create';

    /** Revoke an allow entry (per-record check with the entry's tenant). */
    case RevokeAllowEntry = 'allow_entry.revoke';

    /** Switch the mode of a zone. */
    case ChangeZoneMode = 'zone_mode.change';

    /** Change a runtime setting. */
    case ChangeSetting = 'setting.change';

    /** The appeal queue (0.2 S4). */
    case ViewAppeals = 'appeals.view';

    /** One appeal (per-record check with the appeal's tenant). */
    case ViewAppeal = 'appeal.view';

    /** Approve or reject an appeal (per-record check with the appeal's tenant). */
    case DecideAppeal = 'appeal.decide';

    /** Run the simulator (0.2.1): what a request would be classified and decided as, without side effects. */
    case Simulate = 'simulator.use';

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
            self::ViewOverview, self::ViewDecisions, self::ViewDecision, self::ViewCatalog, self::ViewZones, self::ViewAllowlist, self::ViewSettings, self::ViewAppeals, self::ViewAppeal => self::ACCESS,
            self::CreateAllowEntry, self::RevokeAllowEntry, self::ChangeZoneMode, self::ChangeSetting, self::DecideAppeal, self::Simulate                                                 => self::MANAGE,
        };
    }
}
