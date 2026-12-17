<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute\AiGuardZone;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public knowledge-base pages (zone `kb` by attribute); `raw()` is in zone `api` by its method attribute.
 */
#[AiGuardZone('kb')]
final class KbController
{
    /**
     * A page; echoes the verdict class the guard left on the request.
     */
    public function show(Request $request, string $page): Response
    {
        $verdict = $request->attributes->get(AiGuardListener::VERDICT_ATTRIBUTE);

        return new Response('kb:' . $page . ':' . ($verdict instanceof Verdict ? $verdict->class->value : 'none'));
    }

    /**
     * A JSON endpoint in zone `api`.
     */
    #[AiGuardZone('api')]
    public function raw(): Response
    {
        return new Response('{"ok":true}', 200, ['Content-Type' => 'application/json']);
    }
}
