<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Form;

/**
 * FormKit profile of the bundle's forms (REQ-TWIG-005), prepended by the bundle when the host does not declare it
 * (labels in the `NowoAiGuardBundle` domain).
 */
final class FormProfile
{
    /** The profile name. */
    public const NAME = 'ai_guard';

    /** Translation domain of the labels. */
    public const DOMAIN = 'NowoAiGuardBundle';
}
