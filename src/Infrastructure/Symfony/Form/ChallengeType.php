<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The form of the challenge interstitial (0.2 S3): the zone and the return path as hidden fields, posted with the
 * provider's solution field to the verify endpoint. Created unnamed, so the fields post as `zone` and `return`. No
 * CSRF token: the page is public and stateless, the proof of work is single use, and a forged post only gives the
 * visitor a pass of their own. The verify endpoint reads and re-checks every value.
 *
 * @extends AbstractType<array{zone: string, return: string}>
 */
final class ChallengeType extends AbstractType
{
    /**
     * Adds `zone` and `return`.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('zone', HiddenType::class)->add('return', HiddenType::class);
    }

    /**
     * Array data, POST, no CSRF token.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'      => null,
            'method'          => 'POST',
            'csrf_protection' => false,
        ]);
    }
}
