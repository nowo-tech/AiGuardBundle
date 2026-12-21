<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Routing;

use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\AdminController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\AppealAdminController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\AppealController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\ChallengeController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\PolicyController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\SimulatorController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The routes of the admin pages under `ui.path_prefix` (default `/admin/ai-guard`): overview, decisions, decision,
 * catalog (0.2 S1); zones, zone, zone mode, settings, setting, and with `allowlist.database` the allowlist, new entry
 * and revoke (0.2 S2); the public challenge verify endpoint when a zone opted in to challenges (0.2 S3, also with
 * the pages off); with `appeals.enabled` the public appeal form and status page (0.2 S4, also with the pages off) and
 * the appeal queue, appeal and review routes; with `ui.simulator` the simulator (0.2.1). The change routes answer GET (the form page, or its fragment for the deferred dialog) and POST. Import it with `resource: . type: nowo_ai_guard` (docs/INSTALLATION.md); nothing is registered while
 * `ui.enabled` is false and no zone opted in to challenges.
 */
final class AiGuardRouteLoader extends Loader
{
    /** Loader type. */
    public const TYPE = 'nowo_ai_guard';

    /** `GET {prefix}/`. */
    public const OVERVIEW = 'nowo_ai_guard_overview';

    /** `GET {prefix}/decisions`. */
    public const DECISIONS = 'nowo_ai_guard_decisions';

    /** `GET {prefix}/decisions/{id}`. */
    public const DECISION = 'nowo_ai_guard_decision';

    /** `GET {prefix}/catalog`. */
    public const CATALOG = 'nowo_ai_guard_catalog';

    /** `GET {prefix}/zones`. */
    public const ZONES = 'nowo_ai_guard_zones';

    /** `GET {prefix}/zones/{id}`. */
    public const ZONE = 'nowo_ai_guard_zone';

    /** `GET|POST {prefix}/zones/{id}/mode`. */
    public const ZONE_MODE = 'nowo_ai_guard_zone_mode';

    /** `GET {prefix}/allowlist`. */
    public const ALLOWLIST = 'nowo_ai_guard_allowlist';

    /** `GET|POST {prefix}/allowlist/new`. */
    public const ALLOW_NEW = 'nowo_ai_guard_allow_new';

    /** `GET|POST {prefix}/allowlist/{id}/revoke`. */
    public const ALLOW_REVOKE = 'nowo_ai_guard_allow_revoke';

    /** `GET {prefix}/settings`. */
    public const SETTINGS = 'nowo_ai_guard_settings';

    /** `GET|POST {prefix}/settings/{key}`. */
    public const SETTING_EDIT = 'nowo_ai_guard_setting_edit';

    /** `GET {prefix}/appeals` (0.2 S4). */
    public const APPEALS = 'nowo_ai_guard_appeals';

    /** `GET {prefix}/appeals/{id}`. */
    public const APPEAL = 'nowo_ai_guard_appeal';

    /** `GET|POST {prefix}/appeals/{id}/{verdict}` (`approve` or `reject`). */
    public const APPEAL_DECIDE = 'nowo_ai_guard_appeal_decide';

    /** `GET|POST {appeals.path}/{reference}` (public). */
    public const APPEAL_FORM = 'nowo_ai_guard_appeal_form';

    /** `GET {appeals.path}/{reference}/status` (public). */
    public const APPEAL_STATUS = 'nowo_ai_guard_appeal_status';

    /** `GET|POST {prefix}/simulator` (0.2.1, `ui.simulator`). */
    public const SIMULATOR = 'nowo_ai_guard_simulator';

    /** `POST challenge.path` (0.2 S3, public, when a zone opted in to challenges). */
    public const CHALLENGE = 'nowo_ai_guard_challenge';

    /** Requirement of record ids. */
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * @param string|null $prefix the path prefix, null when the pages are off
     * @param bool $allowlist whether the allowlist routes exist (`allowlist.database`)
     * @param string|null $challenge the verify path, null when no zone opted in to challenges
     * @param string|null $appeal the appeal path, null while `appeals.enabled` is false
     * @param bool $simulator whether the simulator route exists (`ui.simulator`)
     */
    public function __construct(private readonly ?string $prefix = null, ?string $env = null, private readonly bool $allowlist = false, private readonly ?string $challenge = null, private readonly ?string $appeal = null, private readonly bool $simulator = false)
    {
        parent::__construct($env);
    }

    /**
     * {@inheritDoc}
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if ($this->challenge !== null) {
            $routes->add(self::CHALLENGE, new Route($this->challenge, ['_controller' => ChallengeController::class . '::verify'], [], [], '', [], ['POST']));
        }
        if ($this->appeal !== null) {
            $public = AppealController::class . '::';
            $ref    = ['reference' => '[0-9A-Za-z]{10}'];
            $routes->add(self::APPEAL_FORM, new Route($this->appeal . '/{reference}', ['_controller' => $public . 'form'], $ref, [], '', [], ['GET', 'HEAD', 'POST']));
            $routes->add(self::APPEAL_STATUS, new Route($this->appeal . '/{reference}/status', ['_controller' => $public . 'status'], $ref, [], '', [], ['GET', 'HEAD']));
        }
        if ($this->prefix === null) {
            return $routes;
        }
        $controller = AdminController::class . '::';
        $routes->add(self::OVERVIEW, new Route($this->prefix . '/', ['_controller' => $controller . 'overview'], [], [], '', [], ['GET', 'HEAD']));
        $routes->add(self::DECISIONS, new Route($this->prefix . '/decisions', ['_controller' => $controller . 'decisions'], [], [], '', [], ['GET', 'HEAD']));
        $routes->add(self::DECISION, new Route($this->prefix . '/decisions/{id}', ['_controller' => $controller . 'decision'], ['id' => self::UUID], [], '', [], ['GET', 'HEAD']));
        $routes->add(self::CATALOG, new Route($this->prefix . '/catalog', ['_controller' => $controller . 'catalog'], [], [], '', [], ['GET', 'HEAD']));
        $policy = PolicyController::class . '::';
        $zone   = ['id' => '[a-z][a-z0-9_]{0,63}'];
        $routes->add(self::ZONES, new Route($this->prefix . '/zones', ['_controller' => $policy . 'zones'], [], [], '', [], ['GET', 'HEAD']));
        $routes->add(self::ZONE, new Route($this->prefix . '/zones/{id}', ['_controller' => $policy . 'zone'], $zone, [], '', [], ['GET', 'HEAD']));
        $routes->add(self::ZONE_MODE, new Route($this->prefix . '/zones/{id}/mode', ['_controller' => $policy . 'zoneMode'], $zone, [], '', [], ['GET', 'HEAD', 'POST']));
        $routes->add(self::SETTINGS, new Route($this->prefix . '/settings', ['_controller' => $policy . 'settings'], [], [], '', [], ['GET', 'HEAD']));
        $routes->add(self::SETTING_EDIT, new Route($this->prefix . '/settings/{key}', ['_controller' => $policy . 'setting'], ['key' => '[a-z][a-z0-9_.]{0,63}'], [], '', [], ['GET', 'HEAD', 'POST']));
        if ($this->allowlist) {
            $routes->add(self::ALLOWLIST, new Route($this->prefix . '/allowlist', ['_controller' => $policy . 'allowlist'], [], [], '', [], ['GET', 'HEAD']));
            $routes->add(self::ALLOW_NEW, new Route($this->prefix . '/allowlist/new', ['_controller' => $policy . 'allowNew'], [], [], '', [], ['GET', 'HEAD', 'POST']));
            $routes->add(self::ALLOW_REVOKE, new Route($this->prefix . '/allowlist/{id}/revoke', ['_controller' => $policy . 'allowRevoke'], ['id' => self::UUID], [], '', [], ['GET', 'HEAD', 'POST']));
        }
        if ($this->simulator) {
            $routes->add(self::SIMULATOR, new Route($this->prefix . '/simulator', ['_controller' => SimulatorController::class . '::simulate'], [], [], '', [], ['GET', 'HEAD', 'POST']));
        }
        if ($this->appeal !== null) {
            $admin = AppealAdminController::class . '::';
            $routes->add(self::APPEALS, new Route($this->prefix . '/appeals', ['_controller' => $admin . 'appeals'], [], [], '', [], ['GET', 'HEAD']));
            $routes->add(self::APPEAL, new Route($this->prefix . '/appeals/{id}', ['_controller' => $admin . 'appeal'], ['id' => self::UUID], [], '', [], ['GET', 'HEAD']));
            $routes->add(self::APPEAL_DECIDE, new Route($this->prefix . '/appeals/{id}/{verdict}', ['_controller' => $admin . 'decide'], ['id' => self::UUID, 'verdict' => 'approve|reject'], [], '', [], ['GET', 'HEAD', 'POST']));
        }

        return $routes;
    }

    /**
     * {@inheritDoc}
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
