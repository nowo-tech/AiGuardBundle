<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Exception;

use Throwable;

/**
 * Marker of every exception the bundle throws. Messages are static or carry ids and codes only, never an IP address,
 * a User-Agent or a header value.
 */
interface AiGuardException extends Throwable
{
}
