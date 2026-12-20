<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

/**
 * Who created an allow entry: an admin (`manual`, admin page or console) or an approved appeal (`appeal`, 0.2 S4).
 */
enum AllowEntrySource: string
{
    /** Created by an admin. */
    case Manual = 'manual';

    /** Created by the approval of an appeal. */
    case Appeal = 'appeal';
}
