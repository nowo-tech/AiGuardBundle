<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

use function array_combine;
use function array_map;

/**
 * The GET filter of the decision list (rootless: top-level query parameters, no CSRF, nothing changes state): the
 * reference search (`q`), zone, class, operator, action, would-action, tenant and a date range (UTC days).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class DecisionFilterType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields in filter-row order: what (reference, zone, class, operator), outcome (action, would-action),
     * who (tenant), when (from, to).
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $zones */
        $zones   = $options['zones'];
        $classes = array_map(static fn (VerdictClass $class): string => $class->value, VerdictClass::cases());
        $actions = array_map(static fn (Action $action): string => $action->value, Action::cases());
        $this->withBuilder($builder, function () use ($zones, $classes, $actions): void {
            $this->addTextField('q', ['required' => false, 'label' => 'ai_guard.admin.filter.reference', 'attr' => ['placeholder' => 'ai_guard.admin.filter.reference_placeholder', 'maxlength' => 32, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            $this->addChoiceField('zone', self::choice('ai_guard.admin.filter.zone', 'ai_guard.admin.filter.any_zone', $zones));
            $this->addChoiceField('class', self::choice('ai_guard.admin.filter.class', 'ai_guard.admin.filter.any_class', $classes));
            $this->addTextField('operator', ['required' => false, 'label' => 'ai_guard.admin.filter.operator', 'attr' => ['placeholder' => 'ai_guard.admin.filter.operator_placeholder', 'maxlength' => 64]]);
            $this->addChoiceField('action', self::choice('ai_guard.admin.filter.action', 'ai_guard.admin.filter.any_action', $actions));
            $this->addChoiceField('would', self::choice('ai_guard.admin.filter.would_action', 'ai_guard.admin.filter.any_would_action', $actions));
            $this->addTextField('tenant', ['required' => false, 'label' => 'ai_guard.admin.filter.tenant', 'attr' => ['placeholder' => 'ai_guard.admin.filter.tenant_placeholder', 'maxlength' => 128]]);
            foreach (['from', 'to'] as $bound) {
                $this->addTypedField($bound, DateType::class, [
                    'required'       => false,
                    'label'          => 'ai_guard.admin.filter.' . $bound,
                    'widget'         => 'single_text',
                    'html5'          => true,
                    'input'          => 'datetime_immutable',
                    'model_timezone' => 'UTC',
                    'view_timezone'  => 'UTC',
                ]);
            }
        });
    }

    /**
     * Array data, GET, no CSRF (a filter changes nothing); `zones` lists the configured zone ids.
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
     * Rootless forms keep the field names as top-level parameters; the prefix names the theme blocks.
     */
    public function getBlockPrefix(): string
    {
        return 'ai_guard_decision_filter';
    }

    /**
     * Options of a choice of literal codes (not translated) with an "any" empty option.
     *
     * @param list<string> $values
     *
     * @return array<string, mixed>
     */
    private static function choice(string $label, string $any, array $values): array
    {
        return [
            'required'                  => false,
            'label'                     => $label,
            'placeholder'               => new TranslatableMessage($any, [], FormProfile::DOMAIN),
            'choice_translation_domain' => false,
            'choices'                   => $values === [] ? [] : array_combine($values, $values),
        ];
    }
}
