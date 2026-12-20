<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

use function array_combine;

/**
 * The GET filter of the appeal queue (rootless, no CSRF: it changes nothing): the reference (as typed: `I` / `L` read
 * as `1`, `O` as `0`), the state, the zone and the tenant.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class AppealFilterType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $zones */
        $zones = $options['zones'];
        $this->withBuilder($builder, function () use ($zones): void {
            $statuses = [];
            foreach (AppealStatus::cases() as $status) {
                $statuses['ai_guard.admin.appeals.status.' . $status->value] = $status->value;
            }
            $this->addTextField('q', ['required' => false, 'label' => 'ai_guard.admin.filter.reference', 'attr' => ['maxlength' => 16, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            $this->addChoiceField('status', ['required' => false, 'label' => 'ai_guard.admin.appeals.field.status', 'placeholder' => new TranslatableMessage('ai_guard.admin.allow.any_status', [], FormProfile::DOMAIN), 'choices' => $statuses]);
            $this->addChoiceField('zone', [
                'required'                  => false,
                'label'                     => 'ai_guard.admin.column.zone',
                'placeholder'               => new TranslatableMessage('ai_guard.admin.filter.any_zone', [], FormProfile::DOMAIN),
                'choice_translation_domain' => false,
                'choices'                   => $zones === [] ? [] : array_combine($zones, $zones),
            ]);
            $this->addTextField('tenant', ['required' => false, 'label' => 'ai_guard.admin.column.tenant', 'attr' => ['maxlength' => 128]]);
        });
    }

    /**
     * Array data, GET, no CSRF; `zones` lists the configured zone ids.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'method'             => 'GET',
            'csrf_protection'    => false,
            'allow_extra_fields' => true,
            'translation_domain' => FormProfile::DOMAIN,
            'zones'              => [],
        ]);
        $resolver->setAllowedTypes('zones', 'string[]');
    }

    /**
     * Prefix of the theme blocks.
     */
    public function getBlockPrefix(): string
    {
        return 'ai_guard_appeal_filter';
    }
}
