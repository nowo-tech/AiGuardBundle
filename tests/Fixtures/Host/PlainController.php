<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Symfony\Component\HttpFoundation\Response;

/**
 * Pages outside the attribute zones (matched by route glob or not at all).
 */
final class PlainController
{
    /**
     * Any page.
     */
    public function page(): Response
    {
        return new Response('plain');
    }
}
