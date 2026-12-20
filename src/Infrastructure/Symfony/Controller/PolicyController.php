<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Controller;

use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Application\Policy\SettingsManager;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Exception\SettingException;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AllowEntryFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AllowEntryType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\ConfirmChangeType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\FormProfile;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\AiGuardGuard;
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

use function array_key_exists;
use function array_keys;
use function count;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_string;
use function min;
use function trim;
use function var_export;

/**
 * The policy pages (0.2 S2): zones and the zone mode switch with its 7-day "would" preview, runtime settings, and with
 * `allowlist.database` the allow entries (create, revoke). Every page goes through {@see AiGuardGuard}; changes need
 * `security.manage_roles` and are checked again with the record's tenant. Change forms post CSRF tokens and open in
 * the deferred dialog (UiKit remote form dialog; the same URL serves the full page without JavaScript). Nothing is
 * kept between requests.
 *
 * @internal
 */
final readonly class PolicyController
{
    /**
     * Creates the controller.
     */
    public function __construct(
        private AiGuardGuard $guard,
        private SettingsManager $settings,
        private PolicySet $policy,
        private PolicyPages $pages,
        private Environment $twig,
        private FormFactoryInterface $forms,
        private TranslatorInterface $translator,
        private RemoteDialogResponder $dialog,
        private UrlGeneratorInterface $urls,
        private ClockInterface $clock,
        private ?AllowlistManager $allowlist = null,
        private ?AllowEntriesStoreInterface $entries = null,
        private int $perPage = 25,
    ) {
    }

    /**
     * `GET {prefix}/zones`.
     */
    public function zones(): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ViewZones);
        $settings = $this->settings->current();
        $rows     = [];
        foreach ($this->zoneList() as $zone) {
            $rows[] = $this->zoneRow($zone, $settings);
        }

        return $this->render('zones', ['page' => $this->pages->zones($rows, $settings->mode->value)]);
    }

    /**
     * `GET {prefix}/zones/{id}`.
     */
    public function zone(string $id): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ViewZones);
        $zone = $this->findZone($id);

        return $this->render('zone', [
            'page'   => $this->pages->zone($this->zoneRow($zone, $this->settings->current()), $this->guard->isGranted(AiGuardAction::ChangeZoneMode, null, $id), $this->settings->writable('zone_modes')),
            'dialog' => PolicyPages::DIALOG,
        ]);
    }

    /**
     * `GET|POST {prefix}/zones/{id}/mode`: the mode form with the 7-day preview (page or dialog fragment).
     */
    public function zoneMode(Request $request, string $id): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ChangeZoneMode, null, $id);
        $zone     = $this->findZone($id);
        $settings = $this->settings->current();
        $back     = $this->urls->generate(AiGuardRouteLoader::ZONE, ['id' => $id]);
        if (!$this->settings->writable('zone_modes')) {
            return $this->readOnly($request, $back);
        }
        $values  = $settings->values();
        $choices = [];
        foreach (Mode::cases() as $mode) {
            $choices['ai_guard.admin.zones.mode_' . $mode->value] = $mode->value;
        }
        $form = $this->forms->createNamed('ai_guard_zone_mode', ConfirmChangeType::class, [
            'expected' => SettingsManager::fingerprint($values['zone_modes']),
            'value'    => ($settings->zoneModes[$id] ?? $zone->mode)->value,
        ], ['choices' => $choices, 'value_label' => 'ai_guard.admin.zones.new_mode', 'action' => $request->getRequestUri()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = self::data($form);
            try {
                $this->settings->changeZoneMode($id, Mode::from($data['value']), $data['expected'], $zone->mode, $this->guard->changer());

                return $this->dialog->redirect($back, request: $request);
            } catch (SettingException $exception) {
                $form->addError(new FormError($this->trans('ai_guard.admin.settings.error.' . $exception->reason)));
            }
        }

        return $this->formPage($request, $form, 'ai_guard.admin.zones.change_title', ['%zone%' => $id], 'ai_guard.admin.zones.change_intro', 'ai_guard.admin.zones.change', $back, 'ai-guard-zone-mode-form', ['preview' => $this->settings->preview($id)]);
    }

    /**
     * `GET {prefix}/settings`.
     */
    public function settings(): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ViewSettings);
        $values   = $this->settings->current()->values();
        $rows     = [];
        $writable = false;
        foreach (AiGuardSettings::DECLARED as $key => [$type, $default]) {
            $canWrite = $this->settings->writable($key);
            $writable = $writable || $canWrite;
            $rows[]   = ['key' => $key, 'value' => $values[$key], 'default' => is_bool($default) ? var_export($default, true) : (is_string($default) ? $default : (string) $default), 'source' => $this->settings->source($key), 'writable' => $canWrite, 'type' => $type];
        }

        return $this->render('settings', [
            'page'   => $this->pages->settings($rows, $this->guard->isGranted(AiGuardAction::ChangeSetting), $writable),
            'dialog' => PolicyPages::DIALOG,
        ]);
    }

    /**
     * `GET|POST {prefix}/settings/{key}` (page or dialog fragment).
     */
    public function setting(Request $request, string $key): Response
    {
        $this->guard->denyUnlessGranted(AiGuardAction::ChangeSetting, null, $key);
        $values = $this->settings->current()->values();
        if (!array_key_exists($key, $values)) {
            throw new NotFoundHttpException('Setting not found.');
        }
        $back = $this->urls->generate(AiGuardRouteLoader::SETTINGS);
        if (!$this->settings->writable($key)) {
            return $this->readOnly($request, $back);
        }
        $options = ['value_label' => 'ai_guard.admin.settings.new_value', 'action' => $request->getRequestUri()];
        if ($key === 'mode') {
            foreach (Mode::cases() as $mode) {
                $options['choices']['ai_guard.admin.zones.mode_' . $mode->value] = $mode->value;
            }
        } else {
            $options['text'] = true;
        }
        $form = $this->forms->createNamed('ai_guard_setting', ConfirmChangeType::class, ['expected' => SettingsManager::fingerprint($values[$key]), 'value' => $values[$key]], $options);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = self::data($form);
            try {
                $this->settings->changeSetting($key, trim($data['value']), $data['expected'], $this->guard->changer());

                return $this->dialog->redirect($back, request: $request);
            } catch (SettingException $exception) {
                $form->addError(new FormError($this->trans('ai_guard.admin.settings.error.' . $exception->reason)));
            }
        }

        return $this->formPage($request, $form, 'ai_guard.admin.settings.edit_title', ['%key%' => $key], 'ai_guard.admin.settings.edit_intro', 'ai_guard.admin.settings.save', $back, 'ai-guard-setting-form');
    }

    /**
     * `GET {prefix}/allowlist?status=&kind=&zone=&tenant=&cursor=`.
     */
    public function allowlist(Request $request): Response
    {
        [$manager, $entries] = $this->allowlistServices();
        $form                = $this->forms->createNamed('', AllowEntryFilterType::class, [], ['zones' => $this->zoneIds()]);
        $form->handleRequest($request);
        $filter = $this->allowFilter($form);
        // ZNS-I2: checked with the filter's tenant only, and the rows are not restricted to the tenants the actor may
        // see: right for instance admins (Q-AG2-9). Before tenant-scoped admins arrive, the query must filter by them.
        $this->guard->denyUnlessGranted(AiGuardAction::ViewAllowlist, $filter?->tenant);
        $now   = $this->clock->now();
        $page  = $filter instanceof AllowEntryFilter ? $entries->page($filter, DecisionCursor::fromString($request->query->get(DecisionCursor::PARAM)), $this->perPage, $now) : null;
        $query = [];
        foreach ($request->query->all() as $name => $value) {
            if ($name !== DecisionCursor::PARAM && is_string($value) && $value !== '') {
                $query[$name] = $value;
            }
        }

        return $this->render('allowlist', [
            'page' => $this->pages->allowlist(
                $page->rows ?? [],
                $form->createView(),
                !$filter instanceof AllowEntryFilter || $filter->isFiltered(),
                $this->guard->isGranted(AiGuardAction::CreateAllowEntry),
                fn (AllowEntry $entry): bool => $this->guard->isGranted(AiGuardAction::RevokeAllowEntry, self::tenantOf($entry), $entry->id),
                $now,
                $manager->maxDays(),
            ),
            'dialog'      => PolicyPages::DIALOG,
            'next_cursor' => $page?->next?->toString(),
            'query'       => $query,
        ]);
    }

    /**
     * `GET|POST {prefix}/allowlist/new` (page or dialog fragment).
     */
    public function allowNew(Request $request): Response
    {
        [$manager] = $this->allowlistServices();
        $this->guard->denyUnlessGranted(AiGuardAction::CreateAllowEntry);
        $form = $this->forms->createNamed('ai_guard_allow', AllowEntryType::class, ['days' => min(30, $manager->maxDays())], ['zones' => $this->zoneIds(), 'max_days' => $manager->maxDays(), 'action' => $request->getRequestUri()]);
        $form->handleRequest($request);
        $back = $this->urls->generate(AiGuardRouteLoader::ALLOWLIST);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = is_array($form->getData()) ? $form->getData() : [];
            $text = static fn (string $name): string => is_string($data[$name] ?? null) ? trim($data[$name]) : '';
            try {
                $tenant = $text('tenant') === '' ? null : new TenantRef($text('tenant'));
            } catch (InvalidValueException) {
                $form->get('tenant')->addError(new FormError($this->trans('ai_guard.admin.decisions.invalid_tenant')));
                $tenant = false;
            }
            if ($tenant !== false) {
                // Per-record check: the tenant the entry will cover.
                $this->guard->denyUnlessGranted(AiGuardAction::CreateAllowEntry, $tenant);
                try {
                    $manager->create(
                        AllowEntryKind::from($text('kind')),
                        $text('value'),
                        $text('zone') === '' ? null : $text('zone'),
                        $tenant,
                        $text('reason'),
                        is_numeric($data['days'] ?? null) ? (int) $data['days'] : 0,
                        $this->guard->changer(),
                    );

                    return $this->dialog->redirect($back, request: $request);
                } catch (AllowEntryException $exception) {
                    $field = ['reason' => 'reason', 'expires' => 'days', 'zone' => 'zone', 'value' => 'value'][$exception->field ?? ''] ?? null;
                    $error = new FormError($this->trans('ai_guard.admin.allow.error.' . ($exception->field ?? $exception->reason)));
                    $field === null ? $form->addError($error) : $form->get($field)->addError($error);
                }
            }
        }

        return $this->formPage($request, $form, 'ai_guard.admin.allow.new', [], 'ai_guard.admin.allow.new_intro', 'ai_guard.admin.allow.create', $back, 'ai-guard-allow-form');
    }

    /**
     * `GET|POST {prefix}/allowlist/{id}/revoke` (page or dialog fragment).
     */
    public function allowRevoke(Request $request, string $id): Response
    {
        [$manager, $entries] = $this->allowlistServices();
        $this->guard->denyUnlessGranted(AiGuardAction::RevokeAllowEntry);
        $entry = $entries->find($id) ?? throw new NotFoundHttpException('Allow entry not found.');
        $this->guard->denyUnlessGranted(AiGuardAction::RevokeAllowEntry, self::tenantOf($entry), $entry->id);
        $form = $this->forms->createNamed('ai_guard_allow_revoke', ConfirmChangeType::class, ['expected' => (string) $entry->version], ['action' => $request->getRequestUri()]);
        $form->handleRequest($request);
        $back = $this->urls->generate(AiGuardRouteLoader::ALLOWLIST);
        if ($form->isSubmitted() && $form->isValid()) {
            $expected = self::data($form)['expected'];
            try {
                $manager->revoke($entry->id, is_numeric($expected) ? (int) $expected : 0, $this->guard->changer());

                return $this->dialog->redirect($back, request: $request);
            } catch (AllowEntryException $exception) {
                $form->addError(new FormError($this->trans('ai_guard.admin.allow.error.' . $exception->reason)));
            }
        }

        return $this->formPage($request, $form, 'ai_guard.admin.allow.revoke_title', ['%kind%' => $entry->kind->value, '%reason%' => $entry->reason], 'ai_guard.admin.allow.revoke_intro', 'ai_guard.admin.allow.revoke', $back, 'ai-guard-allow-revoke-form', ['danger' => true]);
    }

    /**
     * The allowlist services (404 while `allowlist.database` is off).
     *
     * @return array{0: AllowlistManager, 1: AllowEntriesStoreInterface}
     */
    private function allowlistServices(): array
    {
        if (!$this->allowlist instanceof AllowlistManager || !$this->entries instanceof AllowEntriesStoreInterface) {
            throw new NotFoundHttpException('Database allow entries are off.');
        }

        return [$this->allowlist, $this->entries];
    }

    /**
     * The filter of the submitted allowlist filter; null when a field is invalid.
     *
     * @param FormInterface<mixed> $form
     */
    private function allowFilter(FormInterface $form): ?AllowEntryFilter
    {
        if (!$form->isSubmitted()) {
            return new AllowEntryFilter();
        }
        if (!$form->isValid()) {
            return null;
        }
        $data   = is_array($form->getData()) ? $form->getData() : [];
        $text   = static fn (string $key): ?string => is_string($data[$key] ?? null) && trim($data[$key]) !== '' ? trim($data[$key]) : null;
        $tenant = null;
        if (($value = $text('tenant')) !== null) {
            try {
                $tenant = new TenantRef($value);
            } catch (InvalidValueException) {
                $form->get('tenant')->addError(new FormError($this->trans('ai_guard.admin.decisions.invalid_tenant')));

                return null;
            }
        }

        return new AllowEntryFilter(AllowEntryStatus::tryFrom($text('status') ?? ''), AllowEntryKind::tryFrom($text('kind') ?? ''), $text('zone'), $tenant);
    }

    /**
     * The configured zones, then `default`.
     *
     * @return list<Zone>
     */
    private function zoneList(): array
    {
        return [...$this->policy->zones, $this->policy->defaultZone];
    }

    /**
     * The zone ids (choices of the forms).
     *
     * @return list<string>
     */
    private function zoneIds(): array
    {
        $ids = [];
        foreach ($this->zoneList() as $zone) {
            $ids[$zone->id->value] = true;
        }

        return array_keys($ids);
    }

    /**
     * A zone by id (404 for an unknown one).
     */
    private function findZone(string $id): Zone
    {
        foreach ($this->zoneList() as $zone) {
            if ($zone->id->value === $id) {
                return $zone;
            }
        }

        throw new NotFoundHttpException('Zone not found.');
    }

    /**
     * The row of a zone.
     *
     * @return array{zone: string, configured: string, override: ?string, effective: string, rules: int, default_action: string}
     */
    private function zoneRow(Zone $zone, AiGuardSettings $settings): array
    {
        $id = $zone->id->value;

        return [
            'zone'           => $id,
            'configured'     => $zone->mode->value,
            'override'       => ($settings->zoneModes[$id] ?? null)?->value,
            'effective'      => $settings->modeOf($id, $zone->mode)->value,
            'rules'          => count($zone->rules),
            'default_action' => $zone->defaultAction->value,
        ];
    }

    /**
     * The read-only answer of a change route without a settings writer (Q-AG2-10): the console hint.
     */
    private function readOnly(Request $request, string $back): Response
    {
        $template = $this->dialog->template('@NowoAiGuardBundle/admin/read_only.html.twig', '@NowoAiGuardBundle/admin/_read_only_fragment.html.twig', $request);

        return $this->dialog->fragment($this->html($template, ['page' => $this->pages->readOnly($back)], $request->isMethod('POST') ? Response::HTTP_CONFLICT : Response::HTTP_OK));
    }

    /**
     * A change form: the page, or the fragment of the deferred dialog; 422 after a refused submit.
     *
     * @param FormInterface<mixed> $form
     * @param array<string, float|int|string|null> $titleParams
     * @param array<string, mixed> $extra
     */
    private function formPage(Request $request, FormInterface $form, string $title, array $titleParams, ?string $intro, string $submit, string $back, string $testid, array $extra = []): Response
    {
        $template = $this->dialog->template('@NowoAiGuardBundle/admin/form.html.twig', '@NowoAiGuardBundle/admin/_form_fragment.html.twig', $request);

        return $this->dialog->fragment($this->html($template, [
            'page'    => $this->pages->form($title, $titleParams, $intro, $form->createView(), $submit, $back, $testid),
            'preview' => $extra['preview'] ?? null,
            'danger'  => $extra['danger'] ?? false,
        ], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * Renders a page template of the bundle.
     *
     * @param array<string, mixed> $context
     */
    private function render(string $page, array $context): Response
    {
        return $this->html('@NowoAiGuardBundle/admin/' . $page . '.html.twig', $context);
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
     * The `expected` and `value` of a submitted change form.
     *
     * @param FormInterface<mixed> $form
     *
     * @return array{expected: string, value: string}
     */
    private static function data(FormInterface $form): array
    {
        $data = is_array($form->getData()) ? $form->getData() : [];

        return [
            'expected' => is_string($data['expected'] ?? null) ? $data['expected'] : '',
            'value'    => is_string($data['value'] ?? null) ? $data['value'] : '',
        ];
    }

    /**
     * The tenant of an entry.
     */
    private static function tenantOf(AllowEntry $entry): ?TenantRef
    {
        return $entry->tenant === null ? null : new TenantRef($entry->tenant);
    }

    /**
     * A translated text of the bundle.
     */
    private function trans(string $key): string
    {
        return $this->translator->trans($key, [], FormProfile::DOMAIN);
    }
}
