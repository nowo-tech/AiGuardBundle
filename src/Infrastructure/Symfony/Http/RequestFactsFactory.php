<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Http;

use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Symfony\Component\HttpFoundation\Request;

use function is_string;
use function rawurldecode;
use function strtolower;

/**
 * Symfony `Request` ⇒ `RequestFacts` (keeps HTTP types out of the application layer). The client address is the one
 * Symfony resolves through `trusted_proxies` (contract section 14.1): with no trusted proxy it is the peer address;
 * with a too-broad trusted range a client can forge it. Only allowlisted headers are copied.
 */
final readonly class RequestFactsFactory
{
    /** Headers detectors may read (lowercase). */
    public const HEADERS = ['accept', 'accept-language', 'accept-encoding', 'sec-fetch-mode', 'sec-fetch-site', 'sec-fetch-dest', 'sec-ch-ua', 'signature-agent', 'signature-input', 'from'];

    /**
     * Creates the request facts factory.
     */
    public function __construct(private ?CorrelationIdProviderInterface $correlation = null)
    {
    }

    /**
     * The path as the router matches it (percent-decoded, `UrlMatcher` normalisation), so zone and exempt patterns
     * see the same path that selects the controller (audit ZMG-M1).
     */
    public static function path(string $pathInfo): string
    {
        return rawurldecode($pathInfo);
    }

    /**
     * The client address with an IPv4-mapped IPv6 form unmapped (audit ZMG-L1).
     */
    public static function clientIp(string $ip): string
    {
        return Cidr::unmap($ip);
    }

    /**
     * The facts of a request.
     */
    public function create(Request $request): RequestFacts
    {
        $headers = [];
        foreach (self::HEADERS as $name) {
            $value = $request->headers->get($name);
            if (is_string($value) && $value !== '') {
                $headers[$name] = $value;
            }
        }
        $route      = $request->attributes->get('_route');
        $controller = $request->attributes->get('_controller');

        return new RequestFacts(
            $request->getMethod(),
            $request->getScheme(),
            strtolower($request->getHost()),
            self::path($request->getPathInfo()),
            self::clientIp((string) $request->getClientIp()),
            (string) $request->headers->get('User-Agent', ''),
            $headers,
            is_string($route) ? $route : null,
            is_string($controller) ? $controller : null,
            false,
            null,
            $this->correlation?->current()?->value,
        );
    }
}
