<?php

namespace Mrezdev\LaravelTalkto\Services;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Connection;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoAttempt;
use Mrezdev\LaravelTalkto\Models\TalktoEvent;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchClaim;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchTestHooks;
use Mrezdev\LaravelTalkto\Support\TalktoModelConnection;
use Mrezdev\LaravelTalkto\Support\TalktoModelResolver;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAllowance;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Support\TalktoSecurityRedactor;
use PDO;
use RuntimeException;
use Throwable;

/** @internal Operator-initiated recovery of an existing terminal message. */
final class TalktoMessageRecoveryService
{
    private const OPERATION = 'controlled-recovery';

    public function __construct(
        private readonly TalktoModelResolver $models,
        private readonly TalktoCurrentServiceGuard $guard,
        private readonly TalktoRecoveryEligibility $eligibility,
        private readonly TalktoDispatchClaimingService $claims,
        private readonly TalktoSecurityRedactor $redactor,
    ) {}

    /** @return array<string, mixed> */
    public function inspect(TalktoRecoveryRequest $request): array
    {
        try {
            $context = $this->context($request);
            if (isset($context['denial'])) {
                return $context['denial'];
            }

            [$message, $authority] = $context;
            $original = $message->newQuery()->useWritePdo()->where('message_id', $request->messageId)
                ->first(TalktoRecoveryEligibility::MESSAGE_COLUMNS);

            return $this->eligibility->evaluate($request, $authority, $original, false)[0];
        } catch (Throwable) {
            return TalktoRecoveryEligibility::denied('recovery_inspection_failed');
        }
    }

    /** @return array<string, mixed> */
    public function recover(TalktoRecoveryRequest $request): array
    {
        $readyToCommit = false;
        try {
            $context = $this->context($request);
            if (isset($context['denial'])) {
                return $context['denial'];
            }

            [$model, $authority] = $context;
            $connection = $model->getConnection();
            $service = $this->guard->currentService();

            [$result, $claim, $metadata, $runtime, $identity] = TalktoModelConnection::transaction(
                $model,
                function () use ($model, $connection, $authority, $request, $service, &$readyToCommit): array {
                    $message = $model->newQuery()->where('message_id', $request->messageId)->lockForUpdate()
                        ->first(TalktoRecoveryEligibility::MESSAGE_COLUMNS);

                    if ($service !== $this->guard->currentService() || ! $authority->mayInspect($request, $service)) {
                        return [TalktoRecoveryEligibility::denied('authorization_denied'), null, [], null, null];
                    }

                    [$result, $identity, $allowance, $runtime] = $this->eligibility->evaluate($request, $authority, $message, true);
                    if ($message === null || $identity === null || $allowance === null || $runtime === null) {
                        return [$result, null, [], null, null];
                    }

                    $this->consume($connection, $authority, $request, $identity, $allowance);
                    if ($message->getConnection() !== $connection || ! $this->eligibility->storageCompatible($connection, $authority)) {
                        throw new RuntimeException('Recovery storage changed during allowance consumption.');
                    }

                    $claim = $this->claims->claimControlledRecovery($message);
                    if (! $claim->claimed || $claim->message === null || $claim->claimId === null) {
                        throw new RuntimeException('The controlled dispatch claim was not persisted.');
                    }

                    $metadata = $this->auditMetadata($request, $allowance, $result['category'], $claim->claimId) + [
                        'recovery_fingerprint' => $identity->fingerprint,
                        'recovery_attempts_before' => (int) $message->getAttribute('attempts'),
                    ];
                    $this->record($claim->message, 'authorized', $metadata);
                    $this->record($claim->message, 'claimed', $metadata);
                    $readyToCommit = true;

                    return [$result, $claim, $metadata, $runtime, $identity];
                }
            );
        } catch (Throwable) {
            return $readyToCommit
                ? ['status' => 'investigation_required', 'eligible' => false, 'reason' => 'claim_commit_unknown']
                : TalktoRecoveryEligibility::denied('recovery_claim_failed');
        }

        if (! $claim instanceof TalktoDispatchClaim || $claim->message === null || $claim->claimId === null
            || $identity === null || $runtime === null) {
            return $result;
        }

        return $this->publish($request, $claim, $result, $metadata, $runtime, $identity, $connection);
    }

    /** @return array{0: TalktoMessage, 1: TalktoRecoveryAuthority}|array{denial: array<string, mixed>} */
    private function context(TalktoRecoveryRequest $request): array
    {
        if (! app()->bound(TalktoRecoveryAuthority::class)) {
            return ['denial' => TalktoRecoveryEligibility::denied('authorization_required')];
        }

        $authority = app(TalktoRecoveryAuthority::class);
        if (! $authority->mayInspect($request, $this->guard->currentService())) {
            return ['denial' => TalktoRecoveryEligibility::denied('authorization_denied')];
        }

        $class = $this->models->message();
        $model = new $class;
        $connection = $model->getConnection();
        if (! $this->eligibility->storageCompatible($connection, $authority)) {
            return ['denial' => TalktoRecoveryEligibility::denied('incompatible_storage')];
        }

        if (TalktoRecoveryEligibility::hasOpenTransaction($connection)) {
            return ['denial' => TalktoRecoveryEligibility::denied('open_transaction')];
        }

        return [$model, $authority];
    }

    private function consume(
        Connection $connection,
        TalktoRecoveryAuthority $authority,
        TalktoRecoveryRequest $request,
        TalktoRecoveryIdentity $identity,
        TalktoRecoveryAllowance $allowance,
    ): void {
        $pdo = $connection->getPdo();
        if ($authority->connection() !== $connection || ! $this->hasAllowanceTransaction($connection, $pdo)
            || ! $authority->consume($request, $identity, $allowance)) {
            throw new RuntimeException('The durable recovery allowance could not be consumed atomically.');
        }

        $consumed = $authority->allowance($request, $identity, true);
        if ($authority->connection() !== $connection || ! $this->hasAllowanceTransaction($connection, $pdo)
            || $consumed?->id !== $allowance->id
            || $consumed->reasonReference !== $allowance->reasonReference
            || $consumed->consumedBy !== $request->requestId) {
            throw new RuntimeException('The host did not persist the recovery allowance consumption.');
        }
    }

    /** @phpstan-impure The state can change when the host authority runs. */
    private function hasAllowanceTransaction(Connection $connection, PDO $pdo): bool
    {
        return $connection->getPdo() === $pdo && $connection->transactionLevel() === 1 && $pdo->inTransaction();
    }

    /** @return array<string, mixed> */
    private function publish(
        TalktoRecoveryRequest $request,
        TalktoDispatchClaim $claim,
        array $result,
        array $metadata,
        string $runtime,
        TalktoRecoveryIdentity $identity,
        Connection $connection,
    ): array {
        $message = $claim->message;
        $claimId = $claim->claimId;
        $incoming = $message->isIncoming();
        $result['allowance']['consumed'] = true;
        $result['eligible'] = false;
        $result['request_id'] = $request->requestId;
        $result['claim_id'] = $claimId;

        try {
            TalktoDispatchTestHooks::fire('dispatch.before_queue', [
                'operation' => self::OPERATION,
                'message_db_id' => $message->id,
                'message_id' => $message->message_id,
                'direction' => $message->direction,
                'claim_id' => $claimId,
            ]);

            $callback = $result['category'] === 'callback_delivery';
            $route = $incoming
                ? $this->eligibility->incomingRuntime($message)
                : $this->eligibility->runtime($message, $callback);
            if ($route === null || ! hash_equals($runtime, $route[1])
                || ! $this->guard->owns($message) || ! $this->sameStorage($message, $identity, $connection)
                || TalktoRecoveryEligibility::hasOpenTransaction($connection)) {
                throw new RuntimeException('The approved recovery runtime is no longer available.');
            }

            $job = $incoming
                ? ProcessIncomingTalktoMessage::forControlledRecovery((int) $message->id, $claimId, $identity->fingerprint, $runtime)
                : SendTalktoMessage::forControlledRecovery((int) $message->id, $claimId, $identity->fingerprint, $callback, $runtime);
            $job->beforeCommit();
        } catch (Throwable) {
            try {
                if (! $this->sameStorage($message, $identity, $connection)) {
                    return $this->outcome($result, 'investigation_required', 'recovery_storage_changed');
                }

                if (! TalktoRecoveryEligibility::hasOpenTransaction($connection) && $this->claims->compensateMessageClaim($claim)) {
                    $this->record($message, 'dispatch_failed', $metadata + ['outcome' => 'not_published']);

                    return $this->outcome($result, 'dispatch_failed', 'not_published');
                }
            } catch (Throwable) {
                // A failed or superseded compensation must not be retried blindly.
            }

            return $this->investigate($message, $result, $metadata, 'claim_state_changed');
        }

        try {
            $this->push($route[0], $job);
            if (! $this->sameStorage($message, $identity, $connection)) {
                return $this->outcome($result, 'investigation_required', 'recovery_storage_changed');
            }

            $this->record($message, 'dispatched', $metadata + ['outcome' => 'queue_accepted']);
        } catch (Throwable) {
            if (! $this->sameStorage($message, $identity, $connection)) {
                return $this->outcome($result, 'investigation_required', 'recovery_storage_changed');
            }

            return $this->confirmedDestinationResult($message, $identity, $connection, $result, $metadata)
                ?? $this->investigate($message, $result, $metadata, 'publication_unknown');
        }

        try {
            $confirmed = $this->confirmedDestinationResult($message, $identity, $connection, $result, $metadata);
            if ($confirmed !== null) {
                return $confirmed;
            }

            $attempt = TalktoAttempt::query()->useWritePdo()->where('talkto_message_id', $message->id)
                ->where('message_id', $message->message_id)->where('stage', $incoming ? 'destination_processor' : 'transport')
                ->where('attempt_no', ((int) $message->getAttribute('attempts')) + 1)
                ->where('meta->recovery_claim_id', $claimId)
                ->first(['id', 'status', 'http_status', 'meta']);
            $fresh = $message->newQuery()->useWritePdo()->whereKey($message->id)->first(TalktoRecoveryEligibility::MESSAGE_COLUMNS);

            if ($fresh === null || $attempt === null
                || ! $this->sameStorage($fresh, $identity, $connection)
                || ($attempt->meta['response_ignored'] ?? false) === true) {
                return $this->investigate($message, $result, $metadata, $incoming ? 'handler_outcome_unknown' : 'transport_outcome_unknown');
            }

            if ($incoming) {
                return $this->handlerOutcome($fresh, $attempt, $result, $metadata);
            }

            $failureCallback = $attempt->meta['recovery_failure_callback_id'] ?? null;
            if (is_string($failureCallback) && $failureCallback !== '' && $fresh->locked_by === $claimId
                && $fresh->overall_status === 'failed_final' && $fresh->destination_action_status === 'failed_final'
                && $fresh->transport_status === $attempt->status
                && in_array($attempt->status, ['sent', 'failed_final'], true)
                && ($attempt->meta['recovery_fingerprint'] ?? null) === $identity->fingerprint) {
                $accepted = $attempt->status === 'sent';
                $evidence = [
                    'transport_outcome' => $accepted ? 'transport_completed' : 'delivery_outcome_unknown',
                    'destination_outcome' => 'destination_failure_reported',
                    'destination_status' => $fresh->destination_action_status,
                    'callback_message_id' => $failureCallback,
                    'http_status' => $attempt->http_status,
                    'transport_response_received' => $attempt->http_status !== null,
                ];

                return $this->investigate($fresh, $result + $evidence, $metadata + $evidence + ['attempt_id' => $attempt->id],
                    $accepted ? 'destination_outcome_unknown' : 'delivery_outcome_unknown');
            }

            if ($attempt->status === 'sent' && $fresh->transport_status === 'sent' && $fresh->locked_by === null) {
                $this->record($fresh, 'completed', $metadata + ['outcome' => 'transport_completed', 'attempt_id' => $attempt->id]);

                return $this->outcome($result, 'completed', 'transport_completed');
            }

            if ($attempt->status === 'failed_final' && $fresh->overall_status === 'failed_final'
                && $fresh->locked_by === $claimId) {
                $evidence = [
                    'http_status' => $attempt->http_status,
                    'transport_response_received' => $attempt->http_status !== null,
                ];

                return $this->investigate($fresh, $result + $evidence, $metadata + $evidence + ['attempt_id' => $attempt->id], 'delivery_outcome_unknown');
            }
        } catch (Throwable) {
            // Publication has happened. Missing local evidence is not permission to resend.
        }

        return $this->investigate($message, $result, $metadata, $incoming ? 'handler_outcome_unknown' : 'transport_outcome_unknown');
    }

    private function handlerOutcome(TalktoMessage $message, TalktoAttempt $attempt, array $result, array $metadata): array
    {
        $status = $attempt->status;
        if ($message->locked_by !== null || $message->overall_status !== $status || $message->destination_action_status !== $status
            || ! in_array($status, ['succeeded', 'skipped', 'failed_final'], true)) {
            return $this->investigate($message, $result, $metadata, 'handler_outcome_unknown');
        }

        $failed = $status === 'failed_final';
        $outcome = match ($status) {
            'succeeded' => 'handler_completed',
            'skipped' => 'handler_skipped',
            default => 'handler_failed',
        };
        $this->record($message, $failed ? 'failed' : 'completed', $metadata + ['outcome' => $outcome, 'attempt_id' => $attempt->id]);

        return $this->outcome($result, $failed ? 'failed' : 'completed', $outcome);
    }

    private function confirmedDestinationResult(
        TalktoMessage $message,
        TalktoRecoveryIdentity $identity,
        Connection $connection,
        array $result,
        array $metadata,
    ): ?array {
        if (! $message->isOutgoing()) {
            return null;
        }

        try {
            $fresh = $message->newQuery()->useWritePdo()->whereKey($message->id)->first(TalktoRecoveryEligibility::MESSAGE_COLUMNS);
            if ($fresh === null || ! $this->sameStorage($fresh, $identity, $connection)
                || $fresh->overall_status !== 'completed' || $fresh->destination_action_status !== 'succeeded'
                || TalktoDispatchClaimingService::isControlledRecoveryClaim($fresh)) {
                return null;
            }

            $event = TalktoEvent::query()->useWritePdo()->where('talkto_message_id', $message->id)
                ->where('message_id', $message->message_id)->where('event_type', 'message_recovery_callback_confirmed')
                ->where('meta->claim_id', $metadata['claim_id'])->where('meta->recovery_fingerprint', $identity->fingerprint)
                ->orderByDesc('id')->first();
            if ($event === null || ($event->meta['outcome'] ?? null) !== 'destination_result_confirmed') {
                return null;
            }

            $proof = array_intersect_key($event->meta, array_flip(['callback_message_id', 'attempt_id', 'http_status', 'transport_response_received']));
            $this->record($fresh, 'completed', $metadata + $proof + ['outcome' => 'destination_result_confirmed']);

            return $this->outcome($result + $proof, 'completed', 'destination_result_confirmed');
        } catch (Throwable) {
            return null;
        }
    }

    private function push(Queue $queue, SendTalktoMessage|ProcessIncomingTalktoMessage $job): void
    {
        $queue->push($job);
    }

    private function outcome(array $result, string $status, string $reason): array
    {
        return [...$result, 'status' => $status, 'reason' => $reason];
    }

    private function sameStorage(TalktoMessage $message, TalktoRecoveryIdentity $identity, Connection $connection): bool
    {
        try {
            return $message->getConnection() === $connection && TalktoRecoveryIdentity::fromMessage($message)->fingerprint === $identity->fingerprint;
        } catch (Throwable) {
            return false;
        }
    }

    private function investigate(TalktoMessage $message, array $result, array $metadata, string $reason): array
    {
        try {
            $this->record($message, 'investigation_required', $metadata + ['outcome' => $reason]);
        } catch (Throwable) {
            // The host allowance stays consumed even if audit storage is unavailable.
        }

        return $this->outcome($result, 'investigation_required', $reason);
    }

    private function auditMetadata(TalktoRecoveryRequest $request, TalktoRecoveryAllowance $allowance, string $category, string $claimId): array
    {
        $reason = $request->auditReasonCode();

        return [
            'request_id' => $request->requestId,
            'operator_type' => $request->operatorType,
            'operator_id' => $this->redactor->redactText($request->operatorId),
            ...($reason !== null ? ['reason' => $reason] : ['reason_reference' => $allowance->reasonReference]),
            'allowance_id' => $this->redactor->redactText($allowance->id),
            'category' => $category,
            'claim_id' => $claimId,
        ];
    }

    private function record(TalktoMessage $message, string $event, array $metadata): void
    {
        $class = $this->models->event();
        $entry = new $class([
            'talkto_message_id' => $message->id,
            'message_id' => $message->message_id,
            'service_name' => $message->isIncoming() ? $message->target_service : $message->source_service,
            'event_type' => 'message_recovery_'.$event,
            'old_status' => 'failed_final',
            'new_status' => $message->overall_status,
            'meta' => $metadata,
        ]);

        if ($entry::class !== TalktoEvent::class || $entry->getConnection() !== $message->getConnection()
            || ! $entry->save() || ! $entry->exists) {
            throw new RuntimeException('Required recovery audit evidence could not be persisted.');
        }
    }
}
