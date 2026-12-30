<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\ChallengeType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * A host's form type extension: one more field in the public forms (REQ-TWIG-003), with markup in its label.
 */
final class ExtraFieldExtension extends AbstractTypeExtension
{
    public const LABEL = 'Note <b>for us</b>';

    public static function getExtendedTypes(): iterable
    {
        return [AppealType::class, ChallengeType::class];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('host_note', TextType::class, ['mapped' => false, 'required' => false, 'label' => self::LABEL, 'attr' => ['data-testid' => 'host-note']]);
    }
}
