<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Controller;

use DateInterval;
use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Admin\OverviewReport;
use Nowo\AiGuardBundle\Application\Catalog\CatalogStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\DecisionFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\FormProfile;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\AiGuardGuard;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AdminPages;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function is_array;
use function is_string;
use function trim;

/**
 * The read-only admin pages (0.2 S1): overview, decisions with the search by reference, one decision, catalog
 * status. Every page goes through {@see AiGuardGuard} (house access pattern) before it reads anything; the decision
 * page checks again with the decision's tenant. Reads only; nothing is kept between requests.
 *
 * @internal
 */
final readonly class AdminController
{
    /**
     * @param list<string> $zones configured zone ids (filter choices)
     */
    public function __construct(
        private AiGuardGuard $guard,
        private DecisionReaderInterface $decisions,
        private OverviewReport $overview,
        private CatalogStatus $catalog,
        private AdminPages $pages,
        private Environment $twig,
        private FormFactoryInterface $forms,
        private TranslatorInterface $translator,
        private array $zones = [],
        private int $perPage = 25,
    ) {
    }

    /**
     * `GET {prefix}/`.
     */
    public function overview(): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ViewOverview);

        return $this->render('overview', $this->pages->overview($this->overview->build(), CatalogStatus::overall($this->catalog->sources())));
    }

    /**
     * `GET {prefix}/decisions?q=&zone=&class=&operator=&action=&would=&tenant=&from=&to=&cursor=`.
     */
    public function decisions(Request $request): Response
    {
        $form = $this->forms->createNamed('', DecisionFilterType::class, [], ['zones' => $this->zones]);
        $form->handleRequest($request);
        $filter = $this->filter($form);
        // ZNS-I2: checked with the filter's tenant only, and the rows are not restricted to the tenants the actor may
        // see: right for instance admins (Q-AG2-9). Before tenant-scoped admins arrive, the query must filter by them.
        $this->guard->denyUnlessGranted(AiGuardAction::ViewDecisions, $filter?->tenant);
        $page = $filter instanceof DecisionFilter
            ? $this->decisions->page($filter, DecisionCursor::fromString($request->query->get(DecisionCursor::PARAM)), $this->perPage)
            : new DecisionPage([]);
        $query = [];
        foreach ($request->query->all() as $name => $value) {
            if ($name !== DecisionCursor::PARAM && is_string($value) && $value !== '') {
                $query[$name] = $value;
            }
        }

        return $this->render('decisions', [
            'page'        => $this->pages->decisions($page, $form->createView(), !$filter instanceof DecisionFilter || $filter->isFiltered()),
            'next_cursor' => $page->next?->toString(),
            'query'       => $query,
        ]);
    }

    /**
     * `GET {prefix}/decisions/{id}`: a missing row is 404; the access check carries the row's tenant.
     */
    public function decision(string $id): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ViewDecisions);
        $decision = $this->decisions->find($id);
        if (!$decision instanceof StoredDecision) {
            throw new NotFoundHttpException('Decision not found.');
        }
        $this->guard->denyUnlessGranted(AiGuardAction::ViewDecision, $decision->tenant === null ? null : new TenantRef($decision->tenant), $decision->id);

        return $this->render('decision', ['page' => $this->pages->decision($decision)]);
    }

    /**
     * `GET {prefix}/catalog`.
     */
    public function catalog(): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ViewCatalog);
        $sources = $this->catalog->sources();

        return $this->render('catalog', ['page' => $this->pages->catalog($sources, CatalogStatus::overall($sources), $this->catalog->dataVersion())]);
    }

    /**
     * The filter of the submitted form; null when a field is invalid (the form then carries the error and the list is
     * empty). The reference is normalised (`I` / `L` → `1`, `O` → `0`); `to` is inclusive (the whole UTC day).
     *
     * @param FormInterface<mixed> $form
     */
    private function filter(FormInterface $form): ?DecisionFilter
    {
        if (!$form->isSubmitted()) {
            return new DecisionFilter();
        }
        if (!$form->isValid()) {
            return null;
        }
        $data      = is_array($form->getData()) ? $form->getData() : [];
        $text      = static fn (string $key): ?string => is_string($data[$key] ?? null) && trim($data[$key]) !== '' ? trim($data[$key]) : null;
        $reference = null;
        if (($q = $text('q')) !== null && !($reference = DecisionReference::normalize($q)) instanceof DecisionReference) {
            $form->get('q')->addError(new FormError($this->trans('ai_guard.admin.decisions.invalid_reference')));

            return null;
        }
        $tenant = null;
        if (($value = $text('tenant')) !== null) {
            try {
                $tenant = new TenantRef($value);
            } catch (InvalidValueException) {
                $form->get('tenant')->addError(new FormError($this->trans('ai_guard.admin.decisions.invalid_tenant')));

                return null;
            }
        }
        $from = $data['from'] ?? null;
        $to   = $data['to'] ?? null;

        return new DecisionFilter(
            $text('zone'),
            $text('class'),
            $text('operator'),
            $text('action'),
            $text('would'),
            $tenant,
            $from instanceof DateTimeImmutable ? $from : null,
            $to instanceof DateTimeImmutable ? $to->add(new DateInterval('P1D')) : null,
            $reference,
        );
    }

    /**
     * Renders a page template of the bundle.
     *
     * @param array<string, mixed> $context
     */
    private function render(string $page, array $context): Response
    {
        return new Response($this->twig->render('@NowoAiGuardBundle/admin/' . $page . '.html.twig', $context), Response::HTTP_OK, [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag'  => 'noindex',
        ]);
    }

    /**
     * A translated text of the bundle.
     */
    private function trans(string $key): string
    {
        return $this->translator->trans($key, [], FormProfile::DOMAIN);
    }
}
