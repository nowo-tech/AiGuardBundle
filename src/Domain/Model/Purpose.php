<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * What an operator says a crawler or agent fetches for (catalog `purpose`).
 */
enum Purpose: string
{
    case Training     = 'training';
    case Search       = 'search';
    case UserFetch    = 'user_fetch';
    case Agent        = 'agent';
    case AssistantApi = 'assistant_api';
    case Archive      = 'archive';
    case Ads          = 'ads';
    case Unknown      = 'unknown';
}
