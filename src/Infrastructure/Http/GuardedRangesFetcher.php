<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Http;

use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\RangesFetcherInterface;
use Nowo\OutboundUrlGuardBundle\Exception\UnsafeOutboundUrlException;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuardInterface;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function in_array;
use function is_string;
use function parse_url;
use function strlen;
use function strtolower;

use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * Fetches vendor ranges files (contract section 14.5): https only, host on the allowlist (env-only, default the hosts of
 * the catalog's sources), checked and pinned by OutboundUrlGuard (no private or metadata networks, DNS pinning), no
 * redirects, a timeout and a size cap read while streaming.
 */
final readonly class GuardedRangesFetcher implements RangesFetcherInterface
{
    /**
     * @param list<string> $allowedHosts lowercase host names
     */
    public function __construct(
        private OutboundUrlGuardInterface $guard,
        private array $allowedHosts,
        private float $timeout = 10.0,
        private int $maxBytes = 1_048_576,
        private HttpClientInterface $client = new NativeHttpClient(),
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function fetch(string $url): string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host   = parse_url($url, PHP_URL_HOST);
        if ($scheme !== 'https' || !is_string($host) || !in_array(strtolower($host), $this->allowedHosts, true)) {
            throw new CatalogException('RANGES_HOST_REFUSED', 'The ranges URL is not an allowed https host.');
        }
        try {
            $options  = $this->guard->httpClientOptions($url, true);
            $response = $this->client->request('GET', $url, $options + [
                'max_redirects' => 0,
                'timeout'       => $this->timeout,
                'max_duration'  => $this->timeout * 2,
                'headers'       => ['Accept' => 'application/json'],
                'verify_peer'   => true,
                'verify_host'   => true,
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new CatalogException('RANGES_FETCH_FAILED', 'The ranges URL did not answer 200.');
            }
            $body = '';
            foreach ($this->client->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (strlen($body) > $this->maxBytes) {
                    $response->cancel();

                    throw new CatalogException('RANGES_TOO_LARGE', 'The ranges file is larger than allowed.');
                }
            }
        } catch (UnsafeOutboundUrlException $exception) {
            throw new CatalogException('RANGES_HOST_REFUSED', 'The ranges URL was refused by the outbound guard.', $exception);
        } catch (ExceptionInterface $exception) {
            throw new CatalogException('RANGES_FETCH_FAILED', 'The ranges URL could not be fetched.', $exception);
        }

        return $body;
    }
}
