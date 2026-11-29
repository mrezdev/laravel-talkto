<?php

namespace Mrezdev\LaravelTalkto\Data;

use Mrezdev\LaravelTalkto\Enums\TalktoMessageDirection;
use Mrezdev\LaravelTalkto\Enums\TalktoMessageStatus;

/** The authorized evidence returned by one inspection or recovery request. */
final readonly class TalktoRecoveryResultData
{
    private const REASONS = [
        'eligible' => [null],
        'denied' => [
            'authorization_required', 'authorization_denied', 'message_not_found', 'wrong_service',
            'unsupported_direction', 'incompatible_storage', 'open_transaction', 'recovery_inspection_failed',
            'recovery_claim_failed', 'recovery_allowance_missing', 'recovery_allowance_consumed',
            'destination_owns_failure', 'recovery_evidence_missing', 'business_outcome_uncertain',
            'conflicting_dead_letter', 'audit_reason_unavailable', 'unsafe_worker_ownership',
            'invalid_stored_payload', 'unsupported_runtime_configuration', 'reliable_callback_investigation_required',
            'active_dispatch_claim', 'active_processing', 'terminal_success', 'unsupported_status',
        ],
        'completed' => ['transport_completed', 'handler_completed', 'handler_skipped', 'destination_result_confirmed'],
        'failed' => ['handler_failed'],
        'dispatch_failed' => ['not_published'],
        'investigation_required' => [
            'claim_commit_unknown', 'recovery_storage_changed', 'claim_state_changed', 'publication_unknown',
            'handler_outcome_unknown', 'transport_outcome_unknown', 'destination_outcome_unknown',
            'delivery_outcome_unknown', 'recovery_execution_unknown',
        ],
    ];

    private const CATEGORIES = [
        'outgoing_transport', 'incoming_handler', 'callback_delivery', 'destination_failure', 'business_outcome_uncertain',
    ];

    private const ACTIONS = [
        'process_original', 'redeliver_callback', 'redeliver_original', 'inspect_destination_handler',
        'investigate', 'configure_native_sync_recovery_connection',
    ];

    /** @param array<string, ?string>|null $snapshot The message statuses observed during eligibility evaluation. */
    private function __construct(
        public string $operation,
        public string $status,
        public ?bool $eligible,
        public ?string $reason,
        public ?string $category = null,
        public ?string $action = null,
        public ?array $snapshot = null,
        public ?bool $allowanceConsumed = null,
        public ?string $transportOutcome = null,
        public ?string $destinationOutcome = null,
        public ?string $destinationStatus = null,
        public ?int $httpStatus = null,
        public ?bool $transportResponseReceived = null,
    ) {}

    /**
     * @internal Projects the engine's result onto the public evidence fields.
     *
     * @param  array<string, mixed>  $result
     */
    public static function fromEngineResult(string $operation, array $result): self
    {
        $status = $result['status'] ?? null;
        $reason = $result['reason'] ?? null;
        $allowedStatuses = $operation === 'inspect' ? ['eligible', 'denied'] : ['denied', 'completed', 'failed', 'dispatch_failed', 'investigation_required'];

        if (! is_string($status) || ! in_array($status, $allowedStatuses, true)
            || (! is_string($reason) && $reason !== null) || ! in_array($reason, self::REASONS[$status], true)) {
            return self::unrecognized($operation);
        }

        $canDisclose = ($result['authority_permitted'] ?? null) === true && ($result['message_exists'] ?? null) === true
            && ! in_array($reason, [
                'authorization_required', 'authorization_denied', 'message_not_found', 'wrong_service', 'unsupported_direction',
                'incompatible_storage', 'open_transaction', 'recovery_inspection_failed', 'recovery_claim_failed',
                'claim_commit_unknown', 'recovery_execution_unknown',
            ], true);
        $allowance = $canDisclose && is_array($result['allowance'] ?? null) ? $result['allowance'] : [];
        $allowanceConsumed = ($allowance['exists'] ?? null) === true && is_bool($allowance['consumed'] ?? null)
            ? $allowance['consumed'] : null;
        $category = $canDisclose ? self::knownValue($result['category'] ?? null, self::CATEGORIES) : null;
        $action = $canDisclose ? self::knownValue($result['action'] ?? null, self::ACTIONS) : null;

        if (($status === 'eligible' && (($result['eligible'] ?? null) !== true
                || $category === null || $action === null || $allowanceConsumed !== false))
            || (in_array($status, ['completed', 'failed', 'dispatch_failed'], true) && $allowanceConsumed !== true)) {
            return self::unrecognized($operation);
        }

        $eligible = match ($status) {
            'eligible' => true,
            'denied' => ($result['eligible'] ?? null) === false ? false : null,
            default => null,
        };

        if (! $canDisclose) {
            $action = $reason === 'message_not_found'
                ? self::knownValue($result['action'] ?? null, ['inspect_source_delivery', 'verify_message_identity'])
                : null;

            return new self($operation, $status, $eligible, $reason, action: $action);
        }

        $execution = in_array($status, ['completed', 'failed', 'investigation_required'], true);
        $transport = $execution ? self::transportEvidence($result, $reason) : [];
        $destination = $execution ? self::destinationEvidence($result, $reason) : [];

        return new self(
            operation: $operation,
            status: $status,
            eligible: $eligible,
            reason: $reason,
            category: $category,
            action: $action,
            snapshot: self::snapshot($result),
            allowanceConsumed: $allowanceConsumed,
            transportOutcome: $transport['outcome'] ?? null,
            destinationOutcome: $destination['outcome'] ?? null,
            destinationStatus: $destination['status'] ?? null,
            httpStatus: $transport['http_status'] ?? null,
            transportResponseReceived: $transport['response_received'] ?? null,
        );
    }

    /** True only when a read-only inspection found an eligible request. */
    public function isEligible(): bool
    {
        return $this->operation === 'inspect' && $this->status === 'eligible' && $this->eligible === true;
    }

    public function isDenied(): bool
    {
        return $this->status === 'denied';
    }

    /** True when the requested recovery operation completed. See reason for what completed. */
    public function isCompleted(): bool
    {
        return $this->operation === 'recover' && $this->status === 'completed';
    }

    public function requiresInvestigation(): bool
    {
        return $this->status === 'investigation_required';
    }

    /** @return array<string, string|bool|int|array<string, ?string>|null> */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'status' => $this->status,
            'eligible' => $this->eligible,
            'reason' => $this->reason,
            'category' => $this->category,
            'action' => $this->action,
            'snapshot' => $this->snapshot,
            'allowance_consumed' => $this->allowanceConsumed,
            'transport_outcome' => $this->transportOutcome,
            'destination_outcome' => $this->destinationOutcome,
            'destination_status' => $this->destinationStatus,
            'http_status' => $this->httpStatus,
            'transport_response_received' => $this->transportResponseReceived,
        ];
    }

    private static function unrecognized(string $operation): self
    {
        $status = $operation === 'inspect' ? 'denied' : 'investigation_required';

        return new self($operation, $status, null, 'unrecognized_recovery_result');
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, ?string>
     */
    private static function snapshot(array $result): array
    {
        $direction = $result['direction'] ?? null;

        return [
            'direction' => is_string($direction) ? TalktoMessageDirection::tryFrom($direction)?->value : null,
            'overall_status' => self::messageStatus($result['overall_status'] ?? null),
            'transport_status' => self::messageStatus($result['transport_status'] ?? null),
            'destination_receive_status' => self::messageStatus($result['destination_receive_status'] ?? null),
            'destination_action_status' => self::messageStatus($result['destination_action_status'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{outcome: ?string, http_status: ?int, response_received: ?bool}
     */
    private static function transportEvidence(array $result, ?string $reason): array
    {
        $http = $result['http_status'] ?? null;
        $received = $result['transport_response_received'] ?? null;
        if (is_string($http) && preg_match('/^[1-5][0-9]{2}$/D', $http) === 1) {
            $http = (int) $http;
        }

        return [
            'outcome' => in_array($reason, ['transport_completed', 'delivery_outcome_unknown'], true) ? $reason
                : self::knownValue($result['transport_outcome'] ?? null, ['transport_completed', 'delivery_outcome_unknown']),
            'http_status' => is_int($http) && $http >= 100 && $http <= 599 && $received !== false ? $http : null,
            'response_received' => is_bool($received) ? $received : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{outcome: ?string, status: ?string}
     */
    private static function destinationEvidence(array $result, ?string $reason): array
    {
        return match ($reason) {
            'handler_completed', 'destination_result_confirmed' => ['outcome' => $reason, 'status' => 'succeeded'],
            'handler_skipped' => ['outcome' => $reason, 'status' => 'skipped'],
            'handler_failed' => ['outcome' => $reason, 'status' => 'failed_final'],
            default => [
                'outcome' => self::knownValue($result['destination_outcome'] ?? null, ['destination_failure_reported']),
                'status' => self::messageStatus($result['destination_status'] ?? null),
            ],
        };
    }

    private static function messageStatus(mixed $value): ?string
    {
        return is_string($value) ? TalktoMessageStatus::tryFrom($value)?->value : null;
    }

    /** @param list<string> $values */
    private static function knownValue(mixed $value, array $values): ?string
    {
        return is_string($value) && in_array($value, $values, true) ? $value : null;
    }
}
