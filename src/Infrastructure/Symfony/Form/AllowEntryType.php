<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

use function array_combine;

/**
 * The new allow entry form (POST, CSRF; deferred dialog of the allowlist page): kind, value (an address for a prefix
 * entry, an operator id or a network), zone (empty: every zone), tenant (empty: the whole instance), days until it
 * expires (1..`allowlist.max_days`) and the reason. The values are validated by the allowlist manager, whose errors
 * land on the fields.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class AllowEntryType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields: what (kind, value), where (zone, tenant), how long and why.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $zones */
        $zones = $options['zones'];
        /** @var int $maxDays */
        $maxDays = $options['max_days'];
        $this->withBuilder($builder, function () use ($zones, $maxDays): void {
            $kinds = [];
            foreach (AllowEntryKind::cases() as $kind) {
                $kinds['ai_guard.admin.allow.kind.' . $kind->value] = $kind->value;
            }
            $this->addChoiceField('kind', ['label' => 'ai_guard.admin.allow.field.kind', 'choices' => $kinds, 'help' => 'ai_guard.admin.allow.help.kind']);
            $this->addTextField('value', ['label' => 'ai_guard.admin.allow.field.value', 'help' => 'ai_guard.admin.allow.help.value', 'attr' => ['maxlength' => 64, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            $this->addChoiceField('zone', [
                'required'                  => false,
                'label'                     => 'ai_guard.admin.allow.field.zone',
                'placeholder'               => new TranslatableMessage('ai_guard.admin.allow.every_zone', [], FormProfile::DOMAIN),
                'choice_translation_domain' => false,
                'choices'                   => $zones === [] ? [] : array_combine($zones, $zones),
            ]);
            $this->addTextField('tenant', ['required' => false, 'label' => 'ai_guard.admin.allow.field.tenant', 'help' => 'ai_guard.admin.allow.help.tenant', 'attr' => ['maxlength' => 128]]);
            $this->addTypedField('days', IntegerType::class, ['label' => 'ai_guard.admin.allow.field.days', 'help' => 'ai_guard.admin.allow.help.days', 'help_translation_parameters' => ['%max%' => $maxDays], 'attr' => ['min' => 1, 'max' => $maxDays]]);
            $this->addTextField('reason', ['label' => 'ai_guard.admin.allow.field.reason', 'attr' => ['maxlength' => 255]]);
        });
    }

    /**
     * Array data; `zones` lists the configured zone ids, `max_days` the longest expiry.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'translation_domain' => FormProfile::DOMAIN,
            'zones'              => [],
            'max_days'           => 90,
        ]);
        $resolver->setAllowedTypes('zones', 'string[]');
        $resolver->setAllowedTypes('max_days', 'int');
    }

    /**
     * Prefix of the theme blocks.
     */
    public function getBlockPrefix(): string
    {
        return 'ai_guard_allow_entry';
    }
}
