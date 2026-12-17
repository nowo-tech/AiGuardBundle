<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use function filter_var;
use function mb_strcut;
use function strtolower;
use function strtoupper;

use const FILTER_VALIDATE_IP;

/**
 * What the classifier may know about a request (contract section 3): built by the HTTP edge from the host's request
 * (client IP as resolved by the host's trusted-proxy setup), so no HTTP type enters the Application layer. The
 * User-Agent is cut to 512 bytes; headers are an allowlist with lowercase names.
 */
final readonly class RequestFacts
{
    /** Longest User-Agent kept. */
    public const MAX_USER_AGENT = 512;

    public string $method;

    public string $host;

    public string $clientIp;

    public string $userAgent;

    /**
     * @param string $method HTTP method
     * @param string $host host name (lowercased)
     * @param string $path path without query string
     * @param string $clientIp client IP; anything that is not an IP address becomes ''
     * @param string $userAgent User-Agent (cut to 512 bytes)
     * @param array<string, string> $headers allowlisted headers (lowercase names)
     * @param string|null $routeName matched route name
     * @param string|null $controller matched controller (`Class::method`)
     * @param bool $authenticated whether a principal is known at this stage (false at the edge)
     * @param TenantRef|null $tenant resolved tenant
     * @param string|null $correlationId request correlation id (joins HttpLog entries)
     */
    public function __construct(
        string $method,
        public string $scheme,
        string $host,
        public string $path,
        string $clientIp,
        string $userAgent,
        public array $headers = [],
        public ?string $routeName = null,
        public ?string $controller = null,
        public bool $authenticated = false,
        public ?TenantRef $tenant = null,
        public ?string $correlationId = null,
    ) {
        $this->method    = strtoupper($method);
        $this->host      = strtolower($host);
        $this->clientIp  = filter_var($clientIp, FILTER_VALIDATE_IP) === false ? '' : $clientIp;
        $this->userAgent = mb_strcut($userAgent, 0, self::MAX_USER_AGENT, 'UTF-8');
    }

    /**
     * The same facts with a tenant.
     */
    public function withTenant(?TenantRef $tenant): self
    {
        return new self($this->method, $this->scheme, $this->host, $this->path, $this->clientIp, $this->userAgent, $this->headers, $this->routeName, $this->controller, $this->authenticated, $tenant, $this->correlationId);
    }

    /**
     * A header value ('' when absent).
     */
    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }
}
