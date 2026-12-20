<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The public appeal form (0.2 S4): the message (plain text, at most `message_max` characters), the optional contact
 * e-mail only with `contact` (`appeals.collect_contact`, Q-AG2-6), and as hidden fields the link token of the 403 page
 * (`t`) and the stateless form token (`token`, the CSRF protection: signed with the reference and the visitor's
 * network, an hour long). Symfony's session CSRF is off: the page is public and starts no session. The proof-of-work
 * solution is posted next to the form by the provider's widget. The controller validates every value again.
 *
 * @extends AbstractType<array{message?: string, contact?: string, t?: string, token?: string}>
 */
final class AppealType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var int $max */
        $max = $options['message_max'];
        $builder->add('message', TextareaType::class, [
            'label'                       => 'ai_guard.appeal.message',
            'help'                        => 'ai_guard.appeal.message_help',
            'help_translation_parameters' => ['%max%' => $max],
            'required'                    => true,
            'attr'                        => ['maxlength' => $max, 'rows' => 6, 'data-testid' => 'ai-guard-appeal-message'],
        ]);
        if ($options['contact'] === true) {
            $builder->add('contact', EmailType::class, [
                'label'    => 'ai_guard.appeal.contact',
                'help'     => 'ai_guard.appeal.contact_help',
                'required' => false,
                'attr'     => ['maxlength' => 254, 'autocomplete' => 'email'],
            ]);
        }
        $builder->add('t', HiddenType::class)->add('token', HiddenType::class);
    }

    /**
     * Array data, POST, no session CSRF; `message_max` and `contact` shape the fields.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'method'             => 'POST',
            'csrf_protection'    => false,
            'translation_domain' => FormProfile::DOMAIN,
            'message_max'        => 1000,
            'contact'            => false,
        ]);
        $resolver->setAllowedTypes('message_max', 'int');
        $resolver->setAllowedTypes('contact', 'bool');
    }

    /**
     * Prefix of the theme blocks.
     */
    public function getBlockPrefix(): string
    {
        return 'ai_guard_appeal';
    }
}
