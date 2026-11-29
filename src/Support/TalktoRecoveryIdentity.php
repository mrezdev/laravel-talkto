<?php

namespace Mrezdev\LaravelTalkto\Support;

use InvalidArgumentException;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;

/** Immutable identity of a persisted original, with an opaque fingerprint for host verification. */
final readonly class TalktoRecoveryIdentity
{
    /** @internal Required model columns for identity calculation. */
    public const COLUMNS = [
        'id', 'created_at', 'message_id', 'direction', 'source_service', 'target_service',
        'correlation_id', 'parent_message_id', 'business_key', 'idempotency_key',
        'idempotency_fingerprint', 'payload_hash', 'schema_version', 'command',
    ];

    private function __construct(
        public int $databaseId,
        public string $messageId,
        public string $direction,
        public string $service,
        public string $fingerprint,
    ) {}

    /**
     * Derive the identity for trusted enrollment from an original read from
     * storage. Recovery independently derives the identity from the locked row.
     */
    public static function fromMessage(TalktoMessage $message): self
    {
        $identity = $message->getRawOriginal();
        $key = (string) ($identity['id'] ?? '');

        if (array_diff(self::COLUMNS, array_keys($identity)) !== []
            || $message->getKeyName() !== 'id' || (int) $key < 1 || (string) (int) $key !== $key
            || ! is_string($identity['created_at']) || $identity['created_at'] === '') {
            throw new InvalidArgumentException('Recovery requires a supported persisted message identity.');
        }

        $values = [
            $message->getConnection()->getName(),
            $message->getConnection()->getDatabaseName(),
            $message->getTable(),
        ];

        foreach (self::COLUMNS as $column) {
            $values[] = $identity[$column] === null ? null : (string) $identity[$column];
        }

        return new self(
            (int) $key,
            (string) $identity['message_id'],
            (string) $identity['direction'],
            (string) ($identity['direction'] === 'outgoing' ? $identity['source_service'] : $identity['target_service']),
            hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)),
        );
    }
}
