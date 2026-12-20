<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function array_intersect;
use function array_values;
use function is_string;
use function preg_match;

/**
 * Who uses the admin pages: the host's identifier of the signed-in user (1–128 printable characters) and the roles
 * the user holds (role hierarchy already applied). Plain strings, so the access port has no framework type.
 */
final readonly class ActorRef
{
    /** @var list<string> */
    public array $roles;

    /**
     * @param list<string> $roles roles held (reachable roles)
     *
     * @throws InvalidValueException when the identifier is malformed
     */
    public function __construct(public string $id, array $roles = [])
    {
        if (preg_match('/^[\x21-\x7E]{1,128}$/D', $id) !== 1) {
            throw InvalidValueException::of('actor reference');
        }
        $held = [];
        foreach ($roles as $role) {
            if (is_string($role) && $role !== '') {
                $held[$role] = $role;
            }
        }
        $this->roles = array_values($held);
    }

    /**
     * Whether the actor holds one of the roles (an empty list grants nobody).
     *
     * @param list<string> $roles
     */
    public function holdsAny(array $roles): bool
    {
        return array_intersect($this->roles, $roles) !== [];
    }
}
