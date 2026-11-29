<?php

namespace Mrezdev\LaravelTalkto\Services;

use Illuminate\Database\Eloquent\Builder;
use Mrezdev\LaravelTalkto\Enums\TalktoAttemptStatus;
use Mrezdev\LaravelTalkto\Enums\TalktoMessageStatus;
use Mrezdev\LaravelTalkto\Models\TalktoAttempt;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Support\TalktoModelResolver;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use RuntimeException;

/** @internal Settles only controlled deliveries with authenticated destination evidence. */
final class TalktoControlledDeliveryOutcome
{
    public function __construct(
        private readonly TalktoModelResolver $models,
        private readonly TalktoCurrentServiceGuard $guard,
    ) {}

    /** Called by the authenticated callback receiver with the original row locked. */
    public function observeCallback(TalktoMessage $message, string $callbackId): void
    {
        $destinationStatus = $this->controlledDestinationStatus($message);
        if ($destinationStatus === null) {
            return;
        }

        $claimId = (string) $message->locked_by;
        $fingerprint = TalktoRecoveryIdentity::fromMessage($message)->fingerprint;
        $attempts = $this->ownedAttempt($message, $claimId, $fingerprint)->limit(2)->get();
        $attempt = $attempts->count() === 1 ? $attempts->first() : null;

        if ($attempt instanceof TalktoAttempt) {
            if (! $this->matchesOwnedAttempt($attempt, $message, $claimId, $fingerprint)) {
                return;
            }

            if ($attempt->status === TalktoAttemptStatus::Sending->value
                && $message->transport_status === TalktoMessageStatus::Sending->value) {
                // Only the sender knows which HTTP outcome it actually observed.
                $key = $destinationStatus === TalktoMessageStatus::Succeeded
                    ? 'recovery_callback_id' : 'recovery_failure_callback_id';
                if (! isset($attempt->meta[$key])) {
                    $this->saveCallbackEvidence($attempt, $key, $callbackId);
                }

                return;
            }

            if ($destinationStatus !== TalktoMessageStatus::Succeeded) {
                return;
            }

            if (isset($attempt->meta['recovery_failure_callback_id'])
                && in_array($attempt->status, [TalktoAttemptStatus::Sent->value, TalktoAttemptStatus::FailedFinal->value], true)
                && $message->transport_status === $attempt->status) {
                $this->confirm($message, $attempt, $callbackId, $claimId, $fingerprint);

                return;
            }

            if ($attempt->status === TalktoAttemptStatus::FailedFinal->value
                && ($attempt->meta['recovery_delivery_indeterminate'] ?? false) === true) {
                $this->saveCallbackEvidence($attempt, 'recovery_callback_id', $callbackId);
                $this->confirm($message, $attempt, $callbackId, $claimId, $fingerprint);
            }

            return;
        }

        if ($destinationStatus === TalktoMessageStatus::Succeeded && $attempts->isEmpty()
            && $message->transport_status !== TalktoMessageStatus::Sending->value
            && $this->hasUnstartedClaim($message, $claimId, $fingerprint)) {
            $this->confirm($message, null, $callbackId, $claimId, $fingerprint);
        }
    }

    /** Called by the active sender with the original row locked. */
    public function settleObservedCallback(
        TalktoMessage $message,
        TalktoAttempt $startedAttempt,
        string $claimId,
        string $fingerprint,
        ?int $httpStatus,
        ?string $responseExcerpt,
        ?string $errorClass,
    ): bool {
        $destinationStatus = $this->controlledDestinationStatus($message);
        if ($destinationStatus === null || $message->locked_by !== $claimId
            || $message->transport_status !== TalktoMessageStatus::Sending->value
            || TalktoRecoveryIdentity::fromMessage($message)->fingerprint !== $fingerprint) {
            return false;
        }

        $attempt = $this->ownedAttempt($message, $claimId, $fingerprint)->whereKey($startedAttempt->getKey())->first();
        $key = $destinationStatus === TalktoMessageStatus::Succeeded
            ? 'recovery_callback_id' : 'recovery_failure_callback_id';
        $callbackId = $attempt->meta[$key] ?? null;
        if (! $attempt instanceof TalktoAttempt || ! $this->matchesOwnedAttempt($attempt, $message, $claimId, $fingerprint)
            || $attempt->status !== TalktoAttemptStatus::Sending->value
            || ! is_string($callbackId) || $callbackId === '') {
            return false;
        }

        if ($destinationStatus === TalktoMessageStatus::FailedFinal) {
            $this->settleTransportWithReportedFailure($message, $attempt, $httpStatus, $responseExcerpt, $errorClass);

            return true;
        }

        $status = $this->receivedSuccessfulResponse($httpStatus)
            ? TalktoAttemptStatus::Sent->value : TalktoAttemptStatus::Failed->value;
        if (! $attempt->forceFill([
            'status' => $status,
            'http_status' => $httpStatus,
            'response_excerpt' => $responseExcerpt,
            'error_class' => $errorClass,
            'meta' => $attempt->meta + ['response_ignored' => true],
        ])->save()) {
            throw new RuntimeException('The owned transport attempt could not be settled.');
        }

        $this->confirm($message, $attempt, $callbackId, $claimId, $fingerprint);

        return true;
    }

    private function controlledDestinationStatus(TalktoMessage $message): ?TalktoMessageStatus
    {
        if (! TalktoDispatchClaimingService::isControlledRecoveryClaim($message)
            || $message->locked_at === null || ! $this->guard->ownsOutgoing($message)) {
            return null;
        }

        if ($message->overall_status === TalktoMessageStatus::Completed->value
            && $message->destination_action_status === TalktoMessageStatus::Succeeded->value
            && $message->completed_at !== null) {
            return TalktoMessageStatus::Succeeded;
        }

        return $message->overall_status === TalktoMessageStatus::FailedFinal->value
            && $message->destination_action_status === TalktoMessageStatus::FailedFinal->value
            && $message->completed_at === null && $message->failed_at !== null
                ? TalktoMessageStatus::FailedFinal
                : null;
    }

    private function settleTransportWithReportedFailure(
        TalktoMessage $message,
        TalktoAttempt $attempt,
        ?int $httpStatus,
        ?string $responseExcerpt,
        ?string $errorClass,
    ): void {
        $accepted = $this->receivedSuccessfulResponse($httpStatus);
        $status = $accepted ? TalktoAttemptStatus::Sent->value : TalktoAttemptStatus::FailedFinal->value;
        $meta = $accepted ? $attempt->meta : $attempt->meta + ['recovery_delivery_indeterminate' => true];

        // The failure may describe an earlier delivery. Keep the current claim protected.
        if (! $attempt->forceFill([
            'status' => $status,
            'http_status' => $httpStatus,
            'response_excerpt' => $responseExcerpt,
            'error_class' => $errorClass,
            'meta' => $meta,
        ])->save() || ! $message->forceFill([
            'transport_status' => $status,
            'last_http_status' => $httpStatus,
            'last_response' => $responseExcerpt,
            ...($accepted ? ['sent_at' => now()] : []),
        ])->save()) {
            throw new RuntimeException('The owned transport attempt could not be settled.');
        }
    }

    /** @return Builder<TalktoAttempt> */
    private function ownedAttempt(TalktoMessage $message, string $claimId, string $fingerprint): Builder
    {
        $attemptClass = $this->models->attempt();
        $attemptModel = new $attemptClass;
        if ($attemptModel->getConnection() !== $message->getConnection()) {
            throw new RuntimeException('Controlled delivery evidence must share the message connection.');
        }

        return $attemptModel->newQuery()
            ->where('talkto_message_id', $message->id)
            ->where('message_id', $message->message_id)
            ->where('stage', 'transport')
            ->where('attempt_no', (int) $message->getAttribute('attempts'))
            ->where('meta->recovery_claim_id', $claimId)
            ->where('meta->recovery_fingerprint', $fingerprint)
            ->lockForUpdate();
    }

    private function matchesOwnedAttempt(TalktoAttempt $attempt, TalktoMessage $message, string $claimId, string $fingerprint): bool
    {
        return (int) $attempt->talkto_message_id === (int) $message->id
            && $attempt->message_id === $message->message_id
            && $attempt->stage === 'transport'
            && (int) $attempt->attempt_no > 0
            && (int) $attempt->attempt_no === (int) $message->getAttribute('attempts')
            && ($attempt->meta['recovery_claim_id'] ?? null) === $claimId
            && ($attempt->meta['recovery_fingerprint'] ?? null) === $fingerprint;
    }

    private function hasUnstartedClaim(TalktoMessage $message, string $claimId, string $fingerprint): bool
    {
        $eventClass = $this->models->event();
        $eventModel = new $eventClass;
        if ($eventModel->getConnection() !== $message->getConnection()) {
            throw new RuntimeException('Controlled delivery evidence must share the message connection.');
        }

        $event = $eventModel->newQuery()
            ->where('talkto_message_id', $message->id)
            ->where('message_id', $message->message_id)
            ->where('event_type', 'message_recovery_claimed')
            ->where('meta->claim_id', $claimId)
            ->where('meta->recovery_fingerprint', $fingerprint)
            ->first(['id', 'meta']);

        return is_int($event->meta['recovery_attempts_before'] ?? null)
            && $event->meta['recovery_attempts_before'] === (int) $message->getAttribute('attempts');
    }

    private function saveCallbackEvidence(TalktoAttempt $attempt, string $key, string $callbackId): void
    {
        if (! $attempt->forceFill(['meta' => [$key => $callbackId] + $attempt->meta])->save()) {
            throw new RuntimeException('The controlled callback evidence could not be persisted.');
        }
    }

    private function confirm(TalktoMessage $message, ?TalktoAttempt $attempt, string $callbackId, string $claimId, string $fingerprint): void
    {
        $httpStatus = $attempt?->http_status;
        $transportStatus = $this->receivedSuccessfulResponse($httpStatus)
            ? TalktoMessageStatus::Sent->value : TalktoMessageStatus::Received->value;
        $attributes = [
            'transport_status' => $transportStatus,
            'destination_receive_status' => TalktoMessageStatus::Received->value,
            'locked_at' => null,
            'locked_by' => null,
        ];
        if ($attempt !== null) {
            $attributes['last_http_status'] = $httpStatus;
        }

        if (! $message->forceFill($attributes)->save()) {
            throw new RuntimeException('The controlled delivery claim could not be settled.');
        }

        $stored = $message->fresh();
        if (! $stored instanceof TalktoMessage || $stored->locked_by !== null || $stored->locked_at !== null
            || $stored->overall_status !== TalktoMessageStatus::Completed->value
            || $stored->destination_action_status !== TalktoMessageStatus::Succeeded->value
            || $stored->transport_status !== $transportStatus
            || TalktoRecoveryIdentity::fromMessage($stored)->fingerprint !== $fingerprint) {
            throw new RuntimeException('The controlled delivery settlement could not be verified.');
        }

        $eventClass = $this->models->event();
        $eventModel = new $eventClass;
        if ($eventModel->getConnection() !== $message->getConnection()) {
            throw new RuntimeException('Controlled delivery evidence must share the message connection.');
        }

        $event = $eventModel->newQuery()->create([
            'talkto_message_id' => $message->id,
            'message_id' => $message->message_id,
            'service_name' => $this->guard->currentService(),
            'event_type' => 'message_recovery_callback_confirmed',
            'old_status' => $message->overall_status,
            'new_status' => $message->overall_status,
            'meta' => array_filter([
                'claim_id' => $claimId,
                'recovery_fingerprint' => $fingerprint,
                'callback_message_id' => $callbackId,
                'attempt_id' => $attempt?->id,
                'http_status' => $httpStatus,
                'transport_response_received' => $httpStatus !== null,
                'outcome' => 'destination_result_confirmed',
            ], fn (mixed $value): bool => $value !== null),
        ]);

        if (! $event->exists) {
            throw new RuntimeException('The controlled delivery outcome could not be recorded.');
        }
    }

    private function receivedSuccessfulResponse(?int $httpStatus): bool
    {
        return $httpStatus !== null && $httpStatus >= 200 && $httpStatus <= 299;
    }
}
