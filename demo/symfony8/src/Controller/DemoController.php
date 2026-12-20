<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function in_array;

/**
 * Demo pages. Every page reads the verdict the AI guard left on the request (attribute
 * {@see AiGuardListener::VERDICT_ATTRIBUTE}); the guard itself runs before the controller, so a blocked request never
 * reaches this class.
 */
final class DemoController extends AbstractController
{
    /** Pages of the knowledge base. */
    private const PAGES = [
        'intro'    => ['Introduction', 'What the knowledge base covers and how it is protected from AI training crawlers.'],
        'policy'   => ['Crawler policy', 'Verified crawlers of a blocked purpose and spoofed claims are refused with a 403 and a short reference.'],
        'contact'  => ['Contact', 'Operators of a crawler that was refused can quote the reference printed on the 403 page.'],
    ];

    /**
     * Builds the controller.
     */
    public function __construct(private readonly Connection $connection)
    {
    }

    #[Route('/', name: 'demo_home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        return $this->render('demo/home.html.twig', ['verdict' => $this->verdict($request), 'worker' => $request->server->has('FRANKENPHP_WORKER')]);
    }

    #[Route('/docs/{page}', name: 'docs_show', requirements: ['page' => '[a-z0-9-]+'], methods: ['GET'])]
    public function docs(Request $request, string $page): Response
    {
        if (!isset(self::PAGES[$page])) {
            throw $this->createNotFoundException();
        }

        return $this->render('demo/docs.html.twig', [
            'verdict' => $this->verdict($request),
            'title'   => self::PAGES[$page][0],
            'text'    => self::PAGES[$page][1],
            'page'    => $page,
            'pages'   => self::PAGES,
        ]);
    }

    #[Route('/app/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function dashboard(Request $request): Response
    {
        return $this->render('demo/dashboard.html.twig', ['verdict' => $this->verdict($request)]);
    }

    #[Route('/members', name: 'members', methods: ['GET'])]
    public function members(Request $request): Response
    {
        return $this->render('demo/members.html.twig', ['verdict' => $this->verdict($request)]);
    }

    #[Route('/api/ping', name: 'api_ping', methods: ['GET'])]
    public function ping(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function health(): Response
    {
        return new Response('ok', Response::HTTP_OK, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * The latest decision rows and the daily totals (plain DBAL on the bundle tables). The page is in the default
     * zone (observe), outside docs, app and api.
     */
    #[Route('/decisions', name: 'decisions', methods: ['GET'])]
    public function decisions(Request $request): Response
    {
        $rows   = [];
        $totals = [];
        $error  = null;
        try {
            $rows   = $this->connection->fetchAllAssociative(
                'SELECT created_at, zone, verdict_class, operator_id, purpose, band, action, would_action, reason_code, rule_ref, route_name FROM nowo_ai_guard_decision ORDER BY created_at DESC, id DESC LIMIT 50',
            );
            $totals = $this->connection->fetchAllAssociative(
                'SELECT zone, verdict_class, action, would_action, SUM(hits) AS hits FROM nowo_ai_guard_daily_stat GROUP BY zone, verdict_class, action, would_action ORDER BY zone, verdict_class, action, would_action',
            );
        } catch (DbalException $exception) {
            $error = 'The decision tables are not available yet (run make setup).';
        }

        return $this->render('demo/decisions.html.twig', ['rows' => $rows, 'totals' => $totals, 'error' => $error, 'verdict' => $this->verdict($request)]);
    }

    /**
     * The verdict of this request as a plain array for the templates; null when the request was not classified (the
     * guard is off for it, or the path is exempt).
     *
     * @return array<string, mixed>|null
     */
    private function verdict(Request $request): ?array
    {
        $verdict = $request->attributes->get(AiGuardListener::VERDICT_ATTRIBUTE);
        if (!$verdict instanceof Verdict) {
            return null;
        }

        return [
            'class'      => $verdict->class->value,
            'operator'   => $verdict->operatorId,
            'entry'      => $verdict->entryId,
            'purpose'    => $verdict->purpose->value,
            'band'       => $verdict->confidence->band->value,
            'score'      => $verdict->confidence->score,
            'evidence'   => $verdict->evidence,
            'verified'   => $verdict->isVerified(),
            'catalog'    => $verdict->catalogVersion,
        ];
    }
}
