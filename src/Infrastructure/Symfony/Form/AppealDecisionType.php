<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

use function array_combine;

/**
 * The review form of an appeal (POST, CSRF; deferred dialog of the appeal page): `expected` carries the version the
 * page showed (a change made meanwhile is refused), `note` the reply shown to the appellant (required). With
 * `approve`: whether to create an allow entry for the appellant's network, its zone (default the decision's; empty:
 * every zone) and its days (1..`max_days`). The reviewer validates every value.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class AppealDecisionType extends AbstractType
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
        /** @var int $maxDays */
        $maxDays = $options['max_days'];
        $approve = $options['approve'] === true;
        $this->withBuilder($builder, function () use ($zones, $maxDays, $approve): void {
            $this->addTypedField('expected', HiddenType::class);
            $this->addTypedField('note', TextareaType::class, ['label' => 'ai_guard.admin.appeals.field.note', 'help' => 'ai_guard.admin.appeals.help.note', 'attr' => ['maxlength' => 500, 'rows' => 4]]);
            if (!$approve) {
                return;
            }
            $this->addTypedField('allow', CheckboxType::class, ['required' => false, 'label' => 'ai_guard.admin.appeals.field.allow', 'help' => 'ai_guard.admin.appeals.help.allow']);
            $this->addChoiceField('zone', [
                'required'                  => false,
                'label'                     => 'ai_guard.admin.allow.field.zone',
                'placeholder'               => new TranslatableMessage('ai_guard.admin.allow.every_zone', [], FormProfile::DOMAIN),
                'choice_translation_domain' => false,
                'choices'                   => $zones === [] ? [] : array_combine($zones, $zones),
            ]);
            $this->addTypedField('days', IntegerType::class, ['label' => 'ai_guard.admin.allow.field.days', 'help' => 'ai_guard.admin.allow.help.days', 'help_translation_parameters' => ['%max%' => $maxDays], 'attr' => ['min' => 1, 'max' => $maxDays]]);
        });
    }

    /**
     * Array data; `approve` adds the allow entry fields, `zones` and `max_days` shape them.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'translation_domain' => FormProfile::DOMAIN,
            'approve'            => false,
            'zones'              => [],
            'max_days'           => 90,
        ]);
        $resolver->setAllowedTypes('approve', 'bool');
        $resolver->setAllowedTypes('zones', 'string[]');
        $resolver->setAllowedTypes('max_days', 'int');
    }

    /**
     * Prefix of the theme blocks.
     */
    public function getBlockPrefix(): string
    {
        return 'ai_guard_appeal_decision';
    }
}
