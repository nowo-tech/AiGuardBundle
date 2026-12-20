<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The change forms of the policy pages (POST, CSRF; deferred dialogs): `expected` carries what the page showed (the
 * entry version, the fingerprint of a setting) so a change made meanwhile is refused; `choices` adds a choice field
 * `value` (the zone mode), `text` a text field `value` (a setting); with neither it only confirms (revoke).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class ConfirmChangeType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds `expected` and, when asked, `value`.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, string>|null $choices */
        $choices = $options['choices'];
        /** @var string|null $label */
        $label = $options['value_label'];
        $text  = $options['text'] === true;
        $this->withBuilder($builder, function () use ($choices, $label, $text): void {
            $this->addTypedField('expected', HiddenType::class);
            if ($choices !== null) {
                $this->addChoiceField('value', ['label' => $label, 'choices' => $choices, 'expanded' => true]);
            } elseif ($text) {
                $this->addTextField('value', ['label' => $label, 'attr' => ['maxlength' => 1024, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            }
        });
    }

    /**
     * Array data; `choices` (label key => value), `text` and `value_label` shape the `value` field.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'translation_domain' => FormProfile::DOMAIN,
            'choices'            => null,
            'text'               => false,
            'value_label'        => null,
        ]);
        $resolver->setAllowedTypes('choices', ['null', 'string[]']);
        $resolver->setAllowedTypes('text', 'bool');
        $resolver->setAllowedTypes('value_label', ['null', 'string']);
    }

    /**
     * Prefix of the theme blocks.
     */
    public function getBlockPrefix(): string
    {
        return 'ai_guard_change';
    }
}
