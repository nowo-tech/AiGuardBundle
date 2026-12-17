<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Exception;

use RuntimeException;
use Throwable;

/**
 * Catalog data or a ranges source was refused. `code()` is a stable error code (`CATALOG_*`, `RANGES_*`) stored in the
 * catalog state; the message never quotes fetched content.
 */
final class CatalogException extends RuntimeException implements AiGuardException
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
