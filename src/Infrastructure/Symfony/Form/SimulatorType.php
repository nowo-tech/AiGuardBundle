<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_combine;

/**
 * The simulator form (0.2.1, POST, CSRF): the request to judge (User-Agent, client address, method, host, path,
 * optional route name and allowlisted headers, one `Name: value` per line). The values are checked by the controller,
 * whose errors land on the fields.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class SimulatorType extends AbstractType
{
    use FormOptionsTrait;

    /** Methods offered. */
    public const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->withBuilder($builder, function (): void {
            $this->addTextField('ua', ['required' => false, 'label' => 'ai_guard.admin.simulator.field.ua', 'help' => 'ai_guard.admin.simulator.help.ua', 'attr' => ['maxlength' => 512, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            $this->addTextField('ip', ['required' => false, 'label' => 'ai_guard.admin.simulator.field.ip', 'help' => 'ai_guard.admin.simulator.help.ip', 'attr' => ['maxlength' => 45, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            $this->addChoiceField('method', ['label' => 'ai_guard.admin.simulator.field.method', 'choices' => array_combine(self::METHODS, self::METHODS), 'choice_translation_domain' => false]);
            $this->addTextField('host', ['required' => false, 'label' => 'ai_guard.admin.simulator.field.host', 'attr' => ['maxlength' => 253, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            $this->addTextField('path', ['label' => 'ai_guard.admin.simulator.field.path', 'help' => 'ai_guard.admin.simulator.help.path', 'attr' => ['maxlength' => 2048, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            $this->addTextField('route', ['required' => false, 'label' => 'ai_guard.admin.simulator.field.route', 'help' => 'ai_guard.admin.simulator.help.route', 'attr' => ['maxlength' => 255, 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            $this->addTextareaField('headers', ['required' => false, 'label' => 'ai_guard.admin.simulator.field.headers', 'help' => 'ai_guard.admin.simulator.help.headers', 'attr' => ['maxlength' => 4096, 'rows' => 4, 'spellcheck' => 'false']]);
        });
    }

    /**
     * Array data.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'translation_domain' => FormProfile::DOMAIN,
        ]);
    }

    /**
     * Prefix of the theme blocks.
     */
    public function getBlockPrefix(): string
    {
        return 'ai_guard_simulator';
    }
}
