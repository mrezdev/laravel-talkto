<?php

namespace Mrezdev\LaravelTalkto\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Mrezdev\LaravelTalkto\Enums\TalktoMessageDirection;

/** A request for a single controlled recovery with an existing authorization UUID. */
final readonly class TalktoRecoveryRequest
{
    public string $requestId;

    public function __construct(
        public string $messageId,
        public string $direction,
        public string $operatorId,
        public string $operatorType,
        public string $reason,
        string $requestId,
    ) {
        if (trim($messageId) === '' || strlen($messageId) > 100 || preg_match('/^[^\x00-\x20\x7f]+$/uD', $messageId) !== 1) {
            throw new InvalidArgumentException('Invalid recovery message identifier.');
        }

        if (TalktoMessageDirection::tryFrom($direction) === null) {
            throw new InvalidArgumentException('Unsupported recovery direction.');
        }

        if (! in_array($operatorType, ['user', 'service', 'cli'], true)
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,79}$/D', $operatorId) !== 1) {
            throw new InvalidArgumentException('Invalid recovery operator reference.');
        }

        if (trim($reason) === '' || strlen($reason) > 200 || preg_match('/^[^\x00-\x1f\x7f]+$/uD', $reason) !== 1) {
            throw new InvalidArgumentException('Invalid recovery reason.');
        }

        if (! Str::isUuid($requestId)) {
            throw new InvalidArgumentException('A recovery request identifier must be a UUID.');
        }

        $this->requestId = strtolower($requestId);
    }

    /** @internal Resolves the package's recognized audit reason codes. */
    public function auditReasonCode(): ?string
    {
        return match ($this->reason) {
            'peer_delivery_reconciled', 'peer_idempotency_verified', 'callback_delivery_reconciled', 'handler_safety_verified' => $this->reason,
            default => null,
        };
    }
}
