<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Decision;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function array_is_list;
use function is_array;
use function is_bool;
use function is_string;

/**
 * What is written for one decision (contract section 13): scalars only, already minimised (keyed hash of the IP
 * prefix with its key epoch, UA hash, UA excerpt only for bot classes). Also the Messenger payload (`toArray()` /
 * `fromArray()`).
 */
final readonly class DecisionRecord
{
    /** Keys of the array form. */
    private const STRING_KEYS = ['id', 'created_at', 'zone', 'verdict_class', 'purpose', 'band', 'action', 'would_action', 'reason_code', 'rule_ref', 'ip_prefix_hash', 'key_epoch', 'ua_hash', 'catalog_version'];

    /** Nullable keys of the array form. */
    private const NULLABLE_KEYS = ['tenant', 'entry_id', 'operator_id', 'ua_excerpt', 'route_name', 'correlation_id'];

    /**
     * @param list<string> $evidence evidence codes
     * @param bool $storeRow whether a decision row is written (non-allow decisions and the sample); the daily
     *                       aggregate is always written
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $createdAt,
        public string $zone,
        public ?string $tenant,
        public string $verdictClass,
        public ?string $entryId,
        public ?string $operatorId,
        public string $purpose,
        public string $band,
        public string $action,
        public string $wouldAction,
        public string $reasonCode,
        public string $ruleRef,
        public array $evidence,
        public string $ipPrefixHash,
        public string $keyEpoch,
        public string $uaHash,
        public ?string $uaExcerpt,
        public ?string $routeName,
        public ?string $correlationId,
        public string $catalogVersion,
        public bool $storeRow,
    ) {
    }

    /**
     * The UTC day of the decision (`Y-m-d`), the aggregate key.
     */
    public function day(): string
    {
        return $this->createdAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'); // @igor-ignore - DateTimeImmutable: setTimezone() returns a copy
    }

    /**
     * The array form (Messenger payload).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'created_at'      => $this->createdAt->format('Y-m-d\TH:i:s.uP'),
            'zone'            => $this->zone,
            'tenant'          => $this->tenant,
            'verdict_class'   => $this->verdictClass,
            'entry_id'        => $this->entryId,
            'operator_id'     => $this->operatorId,
            'purpose'         => $this->purpose,
            'band'            => $this->band,
            'action'          => $this->action,
            'would_action'    => $this->wouldAction,
            'reason_code'     => $this->reasonCode,
            'rule_ref'        => $this->ruleRef,
            'evidence'        => $this->evidence,
            'ip_prefix_hash'  => $this->ipPrefixHash,
            'key_epoch'       => $this->keyEpoch,
            'ua_hash'         => $this->uaHash,
            'ua_excerpt'      => $this->uaExcerpt,
            'route_name'      => $this->routeName,
            'correlation_id'  => $this->correlationId,
            'catalog_version' => $this->catalogVersion,
            'store_row'       => $this->storeRow,
        ];
    }

    /**
     * Rebuilds a record from its array form.
     *
     * @param array<mixed> $data
     *
     * @throws InvalidValueException when a key is missing or has the wrong type
     */
    public static function fromArray(array $data): self
    {
        $strings = [];
        foreach (self::STRING_KEYS as $key) {
            if (!is_string($data[$key] ?? null)) {
                throw InvalidValueException::of('decision record');
            }
            $strings[$key] = $data[$key];
        }
        $nullable = [];
        foreach (self::NULLABLE_KEYS as $key) {
            $value = $data[$key] ?? null;
            if ($value !== null && !is_string($value)) {
                throw InvalidValueException::of('decision record');
            }
            $nullable[$key] = $value;
        }
        $evidence = $data['evidence'] ?? null;
        if (!is_array($evidence) || !array_is_list($evidence) || !is_bool($data['store_row'] ?? null)) {
            throw InvalidValueException::of('decision record');
        }
        $codes = [];
        foreach ($evidence as $code) {
            if (!is_string($code)) {
                throw InvalidValueException::of('decision record');
            }
            $codes[] = $code;
        }
        $createdAt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $strings['created_at']);
        if ($createdAt === false) {
            throw InvalidValueException::of('decision record');
        }

        return new self(
            $strings['id'],
            $createdAt,
            $strings['zone'],
            $nullable['tenant'],
            $strings['verdict_class'],
            $nullable['entry_id'],
            $nullable['operator_id'],
            $strings['purpose'],
            $strings['band'],
            $strings['action'],
            $strings['would_action'],
            $strings['reason_code'],
            $strings['rule_ref'],
            $codes,
            $strings['ip_prefix_hash'],
            $strings['key_epoch'],
            $strings['ua_hash'],
            $nullable['ua_excerpt'],
            $nullable['route_name'],
            $nullable['correlation_id'],
            $strings['catalog_version'],
            $data['store_row'],
        );
    }
}
