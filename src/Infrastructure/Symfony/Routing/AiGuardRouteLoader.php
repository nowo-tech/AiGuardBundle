<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Routing;

use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\AdminController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The routes of the admin pages under `ui.path_prefix` (default `/admin/ai-guard`): overview, decisions, decision,
 * catalog. Import it with `resource: . type: nowo_ai_guard` (docs/INSTALLATION.md); nothing is registered while
 * `ui.enabled` is false.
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

    /**
     * @param string|null $prefix the path prefix, null when the pages are off
     */
    public function __construct(private readonly ?string $prefix = null, ?string $env = null)
    {
        parent::__construct($env);
    }

    /**
     * {@inheritDoc}
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if ($this->prefix === null) {
            return $routes;
        }
        $controller = AdminController::class . '::';
        $routes->add(self::OVERVIEW, new Route($this->prefix . '/', ['_controller' => $controller . 'overview'], [], [], '', [], ['GET', 'HEAD']));
        $routes->add(self::DECISIONS, new Route($this->prefix . '/decisions', ['_controller' => $controller . 'decisions'], [], [], '', [], ['GET', 'HEAD']));
        $routes->add(self::DECISION, new Route($this->prefix . '/decisions/{id}', ['_controller' => $controller . 'decision'], ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'], [], '', [], ['GET', 'HEAD']));
        $routes->add(self::CATALOG, new Route($this->prefix . '/catalog', ['_controller' => $controller . 'catalog'], [], [], '', [], ['GET', 'HEAD']));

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
