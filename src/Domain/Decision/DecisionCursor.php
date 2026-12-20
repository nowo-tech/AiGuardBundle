<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Decision;

use DateTimeImmutable;
use DateTimeZone;

use function base64_decode;
use function base64_encode;
use function explode;
use function is_string;
use function preg_match;
use function rtrim;
use function strlen;
use function strtr;

/**
 * Keyset position of the decision list (`created_at`, `id` of the last row shown; newest first). The text form is
 * base64url of `Y-m-d H:i:s|uuid`; {@see self::fromString()} accepts nothing else, so a tampered cursor is "no cursor"
 * (the first page). It carries no access decision: the list query still applies the filters and the page checks.
 */
final readonly class DecisionCursor
{
    /** Query parameter of the cursor. */
    public const PARAM = 'cursor';

    /**
     * @param string $createdAt UTC `Y-m-d H:i:s`
     */
    public function __construct(public string $createdAt, public string $id)
    {
    }

    /**
     * The cursor of a row.
     */
    public static function after(StoredDecision $row): self
    {
        return new self($row->createdAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $row->id);
    }

    /**
     * The text form (URL safe).
     */
    public function toString(): string
    {
        return rtrim(strtr(base64_encode($this->createdAt . '|' . $this->id), '+/', '-_'), '=');
    }

    /**
     * Reads a cursor; null for anything that is not one.
     */
    public static function fromString(mixed $value): ?self
    {
        if (!is_string($value) || $value === '' || strlen($value) > 128) {
            return null;
        }
        $raw = base64_decode(strtr($value, '-_', '+/'), true);
        if (!is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $raw) !== 1) {
            return null;
        }
        [$createdAt, $id] = explode('|', $raw, 2);
        $date             = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdAt, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $createdAt) {
            return null;
        }

        return new self($createdAt, $id);
    }
}
