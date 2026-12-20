<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryStatus;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

use function array_combine;

/**
 * The GET filter of the allowlist page (rootless, no CSRF: it changes nothing): state, kind, zone (`*`: entries of
 * every zone) and tenant.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class AllowEntryFilterType extends AbstractType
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
            foreach (AllowEntryStatus::cases() as $status) {
                $statuses['ai_guard.admin.allow.status.' . $status->value] = $status->value;
            }
            $kinds = [];
            foreach (AllowEntryKind::cases() as $kind) {
                $kinds['ai_guard.admin.allow.kind.' . $kind->value] = $kind->value;
            }
            $this->addChoiceField('status', ['required' => false, 'label' => 'ai_guard.admin.allow.field.status', 'placeholder' => new TranslatableMessage('ai_guard.admin.allow.any_status', [], FormProfile::DOMAIN), 'choices' => $statuses]);
            $this->addChoiceField('kind', ['required' => false, 'label' => 'ai_guard.admin.allow.field.kind', 'placeholder' => new TranslatableMessage('ai_guard.admin.allow.any_kind', [], FormProfile::DOMAIN), 'choices' => $kinds]);
            $this->addChoiceField('zone', [
                'required'                  => false,
                'label'                     => 'ai_guard.admin.allow.field.zone',
                'placeholder'               => new TranslatableMessage('ai_guard.admin.filter.any_zone', [], FormProfile::DOMAIN),
                'choice_translation_domain' => false,
                'choices'                   => [AllowEntryFilter::ALL_ZONES => AllowEntryFilter::ALL_ZONES] + ($zones === [] ? [] : array_combine($zones, $zones)),
            ]);
            $this->addTextField('tenant', ['required' => false, 'label' => 'ai_guard.admin.allow.field.tenant', 'attr' => ['maxlength' => 128]]);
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
        return 'ai_guard_allow_filter';
    }
}
