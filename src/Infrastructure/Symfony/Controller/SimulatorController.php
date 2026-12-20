<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Controller;

use Nowo\AiGuardBundle\Application\GuardOutcome;
use Nowo\AiGuardBundle\Application\GuardRequest;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\FormProfile;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\SimulatorType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\RequestFactsFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\AiGuardGuard;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AdminPages;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\PolicyPages;
use Nowo\UiKitBundle\View\DetailItem;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function explode;
use function filter_var;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function round;
use function sprintf;
use function str_contains;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;

use const FILTER_VALIDATE_IP;

/**
 * The simulator page (0.2.1, contract section 19): what a request (User-Agent, address, method, host, path, route,
 * allowlisted headers) would be classified and decided as, through the request-path use case in simulate mode: no
 * event, no decision row, no aggregate, no reverse-DNS candidate, no audit entry, nothing kept. Needs the manage
 * permission ({@see AiGuardAction::Simulate}) and a CSRF token; every value is printed escaped.
 *
 * @internal
 */
final readonly class SimulatorController
{
    /** Most header lines read. */
    public const MAX_HEADERS = 10;

    /**
     * Creates the controller.
     */
    public function __construct(
        private AiGuardGuard $guard,
        private GuardRequest $requests,
        private PolicyPages $pages,
        private Environment $twig,
        private FormFactoryInterface $forms,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * `GET|POST {prefix}/simulator`.
     */
    public function simulate(Request $request): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::Simulate);
        $form = $this->forms->createNamed('ai_guard_simulator', SimulatorType::class, ['method' => 'GET', 'path' => '/'], ['action' => $request->getRequestUri()]);
        $form->handleRequest($request);
        $result = null;
        if ($form->isSubmitted() && $form->isValid()) {
            $facts = $this->facts($form, $request->getHost());
            if ($facts instanceof RequestFacts) {
                $result = $this->result($this->requests->guard($facts, true));
            }
        }
        $back = $this->urls->generate(AiGuardRouteLoader::OVERVIEW);

        return new Response($this->twig->render('@NowoAiGuardBundle/admin/simulator.html.twig', [
            'page'   => $this->pages->form('ai_guard.admin.simulator.title', [], 'ai_guard.admin.simulator.intro', $form->createView(), 'ai_guard.admin.simulator.submit', $back, 'ai-guard-simulator'),
            'result' => $result,
        ]), $form->isSubmitted() && $result === null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK, [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag'  => 'noindex',
        ]);
    }

    /**
     * The facts of the submitted request; null when a field is invalid (the form then carries the error).
     *
     * @param FormInterface<mixed> $form
     */
    private function facts(FormInterface $form, string $defaultHost): ?RequestFacts
    {
        $data  = is_array($form->getData()) ? $form->getData() : [];
        $text  = static fn (string $name): string => is_string($data[$name] ?? null) ? trim($data[$name]) : '';
        $valid = true;
        $ip    = $text('ip');
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $valid = $this->error($form, 'ip');
        }
        $host = $text('host') === '' ? $defaultHost : strtolower($text('host'));
        if (preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/D', $host) !== 1) {
            $valid = $this->error($form, 'host');
        }
        $path  = $text('path');
        $query = strpos($path, '?');
        $path  = $query === false ? $path : substr($path, 0, $query);
        if ($path === '' || $path[0] !== '/' || strlen($path) > 2048 || preg_match('/[\x00-\x20\x7f]/', $path) === 1) {
            $valid = $this->error($form, 'path');
        }
        $route = $text('route');
        if ($route !== '' && preg_match('/^[A-Za-z0-9_.-]{1,255}$/D', $route) !== 1) {
            $valid = $this->error($form, 'route');
        }
        $headers = self::headers($text('headers'));
        if ($headers === null) {
            $valid = $this->error($form, 'headers');
        }
        if (!$valid || $headers === null) {
            return null;
        }

        return new RequestFacts(
            $text('method') === '' ? 'GET' : $text('method'),
            'https',
            $host,
            RequestFactsFactory::path($path),
            RequestFactsFactory::clientIp($ip),
            is_string($data['ua'] ?? null) ? $data['ua'] : '',
            $headers,
            $route === '' ? null : $route,
        );
    }

    /**
     * The allowlisted headers of the text area (`Name: value` per line, at most {@see self::MAX_HEADERS}); null when a
     * line is malformed, names a header the classifier does not read, or there are too many.
     *
     * @return array<string, string>|null
     */
    private static function headers(string $text): ?array
    {
        $headers = [];
        $lines   = 0;
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (++$lines > self::MAX_HEADERS || !str_contains($line, ':')) {
                return null;
            }
            [$name, $value] = explode(':', $line, 2);
            $name           = strtolower(trim($name));
            $value          = trim($value);
            if (!in_array($name, RequestFactsFactory::HEADERS, true) || $value === '' || strlen($value) > 1024 || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1) {
                return null;
            }
            $headers[$name] = $value;
        }

        return $headers;
    }

    /**
     * The result shown: what the request would get (codes only), or that it would not be classified.
     *
     * @return array{classified: bool, items: list<DetailItem>}
     */
    private function result(?GuardOutcome $outcome): array
    {
        if (!$outcome instanceof GuardOutcome) {
            return ['classified' => false, 'items' => []];
        }
        $decision = $outcome->decision;
        $verdict  = $decision->verdict;
        $item     = static fn (string $field, ?string $value): DetailItem => new DetailItem(AdminPages::label('ai_guard.admin.field.' . $field), $value, attributes: ['data-field' => $field]);

        return ['classified' => true, 'items' => [
            $item('zone', sprintf('%s (%s)', $decision->zone->value, $decision->mode->value)),
            $item('class', $verdict->class->value),
            $item('entry', $verdict->entryId),
            $item('operator', $verdict->operatorId),
            $item('purpose', $verdict->purpose->value),
            $item('band', sprintf('%s (%s)', $verdict->confidence->band->value, round($verdict->confidence->score, 3))),
            $item('evidence', $verdict->evidence === [] ? null : implode(', ', $verdict->evidence)),
            $item('action', $decision->action->value),
            $item('would_action', $decision->wouldAction->value),
            $item('reason', $decision->reason->value),
            $item('rule', $decision->ruleRef),
            $item('catalog_version', $verdict->catalogVersion),
        ]];
    }

    /**
     * Adds the error of a field; always false (the form is not valid).
     *
     * @param FormInterface<mixed> $form
     */
    private function error(FormInterface $form, string $field): bool
    {
        $form->get($field)->addError(new FormError($this->translator->trans('ai_guard.admin.simulator.error.' . $field, [], FormProfile::DOMAIN)));

        return false;
    }
}
