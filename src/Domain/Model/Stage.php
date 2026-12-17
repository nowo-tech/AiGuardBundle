<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * Where a verdict was taken: `edge` (before the firewall, 0.1), `identity` (after authentication, 0.4), `client`
 * (from a client-side signal, 0.3).
 */
enum Stage: string
{
    case Edge     = 'edge';
    case Identity = 'identity';
    case Client   = 'client';
}
