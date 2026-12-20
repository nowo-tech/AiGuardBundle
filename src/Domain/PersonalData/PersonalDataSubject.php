<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\PersonalData;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;

use function filter_var;
use function mb_strtolower;
use function strlen;
use function trim;

use const FILTER_VALIDATE_EMAIL;

/**
 * Whose data a data subject request is about (design section 8): an appellant by the contact e-mail they gave
 * (normalised: trimmed, lower case), or a tenant leaving the host.
 */
final readonly class PersonalDataSubject
{
    /**
     * Use {@see self::contact()} or {@see self::tenant()}.
     */
    private function __construct(public ?string $contact, public ?TenantRef $tenant)
    {
    }

    /**
     * An appellant by contact e-mail.
     *
     * @throws InvalidValueException when it is not an e-mail address
     */
    public static function contact(string $email): self
    {
        $email = self::normalizeEmail($email);
        if ($email === null) {
            throw InvalidValueException::of('contact e-mail');
        }

        return new self($email, null);
    }

    /**
     * A tenant.
     */
    public static function tenant(TenantRef $tenant): self
    {
        return new self(null, $tenant);
    }

    /**
     * An e-mail address as stored and hashed (trimmed, lower case, at most 254 bytes); null when it is not one.
     */
    public static function normalizeEmail(string $email): ?string
    {
        $email = mb_strtolower(trim($email));

        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
