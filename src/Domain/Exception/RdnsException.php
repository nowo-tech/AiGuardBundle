<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Exception;

use RuntimeException;
use Throwable;

/**
 * A reverse-DNS lookup failed (0.2.1): `RDNS_TIMEOUT` (no answer within `rdns.lookup_timeout`) or `RDNS_FAILED`
 * (no resolver, a malformed or refused answer). The message never quotes an address or a host name.
 */
final class RdnsException extends RuntimeException implements AiGuardException
{
    /**
     * @param string $errorCode stable error code
     */
    public function __construct(private readonly string $errorCode, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The stable error code.
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
