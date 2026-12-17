<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * How much a zone does (contract section 9.2): `off` (nothing is classified), `observe` (classify and record, never
 * act; the default of every zone), `enforce` (act).
 */
enum Mode: string
{
    case Off     = 'off';
    case Observe = 'observe';
    case Enforce = 'enforce';

    /**
     * The weaker of two modes (a global ceiling or a tenant choice can only lower a zone's mode).
     */
    public function atMost(self $ceiling): self
    {
        return $this->rank() <= $ceiling->rank() ? $this : $ceiling;
    }

    /**
     * Order: off < observe < enforce.
     */
    private function rank(): int
    {
        return match ($this) {
            self::Off     => 0,
            self::Observe => 1,
            self::Enforce => 2,
        };
    }
}
