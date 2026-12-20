<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Controller;

use DateInterval;
use Nowo\AiGuardBundle\Application\Appeal\AppealReviewer;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealException;
use Nowo\AiGuardBundle\Domain\Appeal\AppealFilter;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealDecisionType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\FormProfile;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\AiGuardGuard;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AppealPages;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\PolicyPages;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Psr\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function trim;

/**
 * The appeal pages of the admin area (0.2 S4): the queue (filters, keyset pager, rules whose appeals are often
 * accepted in the last 7 days) and one appeal (decision summary, resolved from the decision row when the appeal
 * arrived first; the message as escaped plain text), with the approve and reject forms in the deferred dialog (the
 * same URL serves the full page without JavaScript). Every page goes through {@see AiGuardGuard} with the appeal's
 * tenant; deciding needs `security.manage_roles` (instance admins in 0.2, Q-AG2-9). Forms post CSRF tokens and the
 * version shown. Nothing is kept between requests.
 *
 * @internal
 */
final readonly class AppealAdminController
{
    /**
     * @param list<string> $zones configured zone ids (with `default`)
     */
    public function __construct(
        private AiGuardGuard $guard,
        private AppealStoreInterface $appeals,
        private AppealReviewer $reviewer,
        private AppealPages $pages,
        private PolicyPages $policy,
        private Environment $twig,
        private FormFactoryInterface $forms,
        private TranslatorInterface $translator,
        private RemoteDialogResponder $dialog,
        private UrlGeneratorInterface $urls,
        private ClockInterface $clock,
        private array $zones,
        private int $perPage = 25,
    ) {
    }

    /**
     * `GET {prefix}/appeals?q=&status=&zone=&tenant=&cursor=`.
     */
    public function appeals(Request $request): Response
    {
        $form = $this->forms->createNamed('', AppealFilterType::class, [], ['zones' => $this->zones]);
        $form->handleRequest($request);
        $filter = $this->filter($form);
        // ZNS-I2: checked with the filter's tenant only, and the rows are not restricted to the tenants the actor may
        // see: right for instance admins (Q-AG2-9). Before tenant-scoped admins arrive, the query must filter by them.
        $this->guard->denyUnlessGranted(AiGuardAction::ViewAppeals, $filter?->tenant);
        $page  = $filter instanceof AppealFilter ? $this->appeals->page($filter, DecisionCursor::fromString($request->query->get(DecisionCursor::PARAM)), $this->perPage) : null;
        $query = [];
        foreach ($request->query->all() as $name => $value) {
            if ($name !== DecisionCursor::PARAM && is_string($value) && $value !== '') {
                $query[$name] = $value;
            }
        }

        return $this->html('@NowoAiGuardBundle/admin/appeals.html.twig', [
            'page'        => $this->pages->appeals($page->rows ?? [], $form->createView(), !$filter instanceof AppealFilter || $filter->isFiltered()),
            'warnings'    => AppealPages::warnings($this->appeals->acceptance($this->clock->now()->sub(new DateInterval('P7D')))),
            'next_cursor' => $page?->next?->toString(),
            'query'       => $query,
        ]);
    }

    /**
     * `GET {prefix}/appeals/{id}`.
     */
    public function appeal(string $id): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ViewAppeals);
        $appeal   = $this->find($id);
        $decision = $this->reviewer->decisionOf($appeal);
        $tenant   = self::tenantOf($appeal, $decision);
        $this->guard->denyUnlessGranted(AiGuardAction::ViewAppeal, $tenant, $appeal->id);

        return $this->html('@NowoAiGuardBundle/admin/appeal.html.twig', [
            'page'    => $this->pages->appeal($appeal, $decision, $decision?->sameNetwork($appeal->ipPrefixHash, $appeal->keyEpoch), $this->guard->isGranted(AiGuardAction::DecideAppeal, $tenant, $appeal->id)),
            'message' => $appeal->message,
            'dialog'  => PolicyPages::DIALOG,
        ]);
    }

    /**
     * `GET|POST {prefix}/appeals/{id}/{approve|reject}` (page or dialog fragment).
     */
    public function decide(Request $request, string $id, string $verdict): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::DecideAppeal);
        $appeal   = $this->find($id);
        $decision = $this->reviewer->decisionOf($appeal);
        $this->guard->denyUnlessGranted(AiGuardAction::DecideAppeal, self::tenantOf($appeal, $decision), $appeal->id);
        $approve = $verdict === 'approve';
        $zone    = $appeal->zone ?? $decision?->zone;
        // ZNS-I1: an appeal sent from another network than the decision's starts with "allow" unchecked (whoever posts
        // a shared link first decides the network an approval allows): the reviewer must choose it
        $form = $this->forms->createNamed('ai_guard_appeal_' . $verdict, AppealDecisionType::class, [
            'expected' => (string) $appeal->version,
            'allow'    => $decision?->sameNetwork($appeal->ipPrefixHash, $appeal->keyEpoch) !== false,
            'zone'     => $zone !== null && in_array($zone, $this->zones, true) ? $zone : null,
            'days'     => $this->reviewer->allowDays(),
        ], ['approve' => $approve, 'zones' => $this->zones, 'max_days' => $this->reviewer->maxDays(), 'action' => $request->getRequestUri()]);
        $form->handleRequest($request);
        $back = $this->urls->generate(AiGuardRouteLoader::APPEAL, ['id' => $appeal->id]);
        if ($appeal->status !== AppealStatus::Open) {
            $form->addError(new FormError($this->trans('ai_guard.admin.appeals.error.not_open')));
        } elseif ($form->isSubmitted() && $form->isValid()) {
            $data     = is_array($form->getData()) ? $form->getData() : [];
            $expected = is_numeric($data['expected'] ?? null) ? (int) $data['expected'] : 0;
            $note     = is_string($data['note'] ?? null) ? $data['note'] : '';
            try {
                if ($approve) {
                    $zone = is_string($data['zone'] ?? null) && trim($data['zone']) !== '' ? trim($data['zone']) : null;
                    $this->reviewer->approve($appeal, $expected, $note, ($data['allow'] ?? false) === true, $zone, is_numeric($data['days'] ?? null) ? (int) $data['days'] : 0, $this->guard->changer());
                } else {
                    $this->reviewer->reject($appeal, $expected, $note, $this->guard->changer());
                }

                return $this->dialog->redirect($back, request: $request);
            } catch (AppealException|AllowEntryException $exception) {
                $this->fieldError($form, $exception);
            }
        }

        return $this->formPage($request, $form, $approve, $appeal, $back);
    }

    /**
     * Puts a refusal on its field (or on the form).
     *
     * @param FormInterface<mixed> $form
     */
    private function fieldError(FormInterface $form, AppealException|AllowEntryException $exception): void
    {
        if ($exception instanceof AllowEntryException) {
            $field = ['expires' => 'days', 'zone' => 'zone'][$exception->field ?? ''] ?? null;
            $error = new FormError($this->trans('ai_guard.admin.allow.error.' . ($exception->field ?? $exception->reason)));
        } else {
            $field = $exception->field === 'note' ? 'note' : null;
            $error = new FormError($this->trans('ai_guard.admin.appeals.error.' . ($exception->field ?? $exception->reason)));
        }
        $field === null ? $form->addError($error) : $form->get($field)->addError($error);
    }

    /**
     * The approve or reject form: the page, or the fragment of the deferred dialog; 422 after a refused submit.
     *
     * @param FormInterface<mixed> $form
     */
    private function formPage(Request $request, FormInterface $form, bool $approve, Appeal $appeal, string $back): Response
    {
        $template = $this->dialog->template('@NowoAiGuardBundle/admin/form.html.twig', '@NowoAiGuardBundle/admin/_form_fragment.html.twig', $request);
        $key      = $approve ? 'approve' : 'reject';

        return $this->dialog->fragment($this->html($template, [
            'page'    => $this->policy->form('ai_guard.admin.appeals.' . $key . '_title', ['%reference%' => $appeal->reference], 'ai_guard.admin.appeals.' . $key . '_intro', $form->createView(), 'ai_guard.admin.appeals.' . $key, $back, 'ai-guard-appeal-' . $key . '-form'),
            'preview' => null,
            'danger'  => !$approve,
        ], $form->isSubmitted() || $form->getErrors()->count() > 0 ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * The filter of the submitted queue filter; null when a field is invalid.
     *
     * @param FormInterface<mixed> $form
     */
    private function filter(FormInterface $form): ?AppealFilter
    {
        if (!$form->isSubmitted()) {
            return new AppealFilter();
        }
        if (!$form->isValid()) {
            return null;
        }
        $data      = is_array($form->getData()) ? $form->getData() : [];
        $text      = static fn (string $key): ?string => is_string($data[$key] ?? null) && trim($data[$key]) !== '' ? trim($data[$key]) : null;
        $reference = null;
        if (($value = $text('q')) !== null) {
            $reference = DecisionReference::normalize($value);
            if (!$reference instanceof DecisionReference) {
                $form->get('q')->addError(new FormError($this->trans('ai_guard.admin.decisions.invalid_reference')));

                return null;
            }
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

        return new AppealFilter(AppealStatus::tryFrom($text('status') ?? ''), $text('zone'), $tenant, $reference);
    }

    /**
     * An appeal by id (404 for an unknown one).
     */
    private function find(string $id): Appeal
    {
        return $this->appeals->find($id) ?? throw new NotFoundHttpException('Appeal not found.');
    }

    /**
     * The tenant of an appeal (copied from its decision, or the decision's own while not copied).
     */
    private static function tenantOf(Appeal $appeal, ?StoredDecision $decision): ?TenantRef
    {
        $tenant = $appeal->tenant ?? $decision?->tenant;

        return $tenant === null ? null : new TenantRef($tenant);
    }

    /**
     * Renders a template, never cached, never indexed.
     *
     * @param array<string, mixed> $context
     */
    private function html(string $template, array $context, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render($template, $context), $status, ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']);
    }

    /**
     * A translated text of the bundle.
     */
    private function trans(string $key): string
    {
        return $this->translator->trans($key, [], FormProfile::DOMAIN);
    }
}
