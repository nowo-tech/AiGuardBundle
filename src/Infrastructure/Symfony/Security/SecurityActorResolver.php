<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Security;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Port\ActorResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_values;

/**
 * The default actor resolver: `getUserIdentifier()` and the reachable roles of the signed-in Symfony user, read from
 * the token storage on every call (nothing kept). Null without SecurityBundle, without a user, or for an identifier
 * that is not 1–128 printable characters.
 */
final readonly class SecurityActorResolver implements ActorResolverInterface
{
    /**
     * Creates the resolver.
     */
    public function __construct(private ?TokenStorageInterface $tokens = null, private ?RoleHierarchyInterface $roleHierarchy = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function current(): ?ActorRef
    {
        $user = $this->tokens?->getToken()?->getUser();
        if (!$user instanceof UserInterface) {
            return null;
        }
        $roles = $user->getRoles();
        if ($this->roleHierarchy instanceof RoleHierarchyInterface) {
            $roles = $this->roleHierarchy->getReachableRoleNames($roles);
        }

        try {
            return new ActorRef($user->getUserIdentifier(), array_values($roles));
        } catch (InvalidValueException) {
            return null;
        }
    }
}
