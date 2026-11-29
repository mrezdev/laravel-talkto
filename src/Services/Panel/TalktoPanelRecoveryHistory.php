<?php

namespace Mrezdev\LaravelTalkto\Services\Panel;

use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Enums\TalktoMessageStatus;
use Mrezdev\LaravelTalkto\Services\TalktoCurrentServiceGuard;
use Mrezdev\LaravelTalkto\Support\TalktoModelResolver;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Throwable;

/** @internal Request-scoped recovery history. */
final class TalktoPanelRecoveryHistory
{
    private const EVENTS = [
        'message_recovery_authorized',
        'message_recovery_claimed',
        'message_recovery_dispatched',
        'message_recovery_completed',
        'message_recovery_failed',
        'message_recovery_dispatch_failed',
        'message_recovery_investigation_required',
    ];

    private const OUTCOMES = [
        'not_published', 'queue_accepted', 'transport_completed', 'handler_completed', 'handler_skipped',
        'handler_failed', 'destination_result_confirmed', 'claim_state_changed', 'publication_unknown',
        'handler_outcome_unknown', 'transport_outcome_unknown', 'destination_outcome_unknown', 'delivery_outcome_unknown',
    ];

    public function __construct(
        private readonly TalktoModelResolver $models,
        private readonly TalktoCurrentServiceGuard $guard,
    ) {}

    /** @return list<array{timestamp: ?string, event: string, old_status: ?string, new_status: ?string, reason: ?string, outcome: ?string}>|null */
    public function forResult(TalktoRecoveryRequest $request, TalktoRecoveryResultData $result): ?array
    {
        if (($result->snapshot['direction'] ?? null) !== $request->direction) {
            return null;
        }

        try {
            $messageClass = $this->models->message();
            $original = $messageClass::query()->useWritePdo()
                ->where('message_id', $request->messageId)
                ->where('direction', $request->direction)
                ->where($request->direction === 'incoming' ? 'target_service' : 'source_service', $this->guard->currentService())
                ->first(TalktoRecoveryIdentity::COLUMNS);

            if ($original === null || $original->message_id !== $request->messageId
                || $original->direction !== $request->direction || ! $this->guard->owns($original)) {
                return null;
            }

            $identity = TalktoRecoveryIdentity::fromMessage($original);
            $eventClass = $this->models->event();
            $eventModel = new $eventClass;
            if ($eventModel->getConnection() !== $original->getConnection()) {
                return null;
            }

            // Callback confirmation events without request and actor evidence are not public here.
            $query = $eventClass::query()->useWritePdo()
                ->where('talkto_message_id', $identity->databaseId)
                ->where('message_id', $identity->messageId)
                ->where('service_name', $identity->service)
                ->whereIn('event_type', self::EVENTS)
                ->where('meta->request_id', $request->requestId)
                ->where('meta->operator_type', $request->operatorType)
                ->where('meta->operator_id', $request->operatorId)
                ->where('meta->recovery_fingerprint', $identity->fingerprint);

            // Select bounded keys first so the database never sorts wide audit metadata.
            $key = $eventModel->getKeyName();
            $ids = (clone $query)->orderByDesc($key)->limit(20)->pluck($key);
            if ($ids->isEmpty()) {
                return [];
            }

            $history = [];
            foreach ($query->whereKey($ids->all())->get([
                $key, 'talkto_message_id', 'message_id', 'service_name', 'event_type', 'old_status', 'new_status', 'meta', 'created_at',
            ])->sortByDesc($key) as $event) {
                $meta = $event->meta;
                // MySQL comparisons can be case-insensitive. Recheck each audit binding exactly.
                if ((int) $event->talkto_message_id !== $identity->databaseId || $event->message_id !== $identity->messageId
                    || $event->service_name !== $identity->service || ! in_array($event->event_type, self::EVENTS, true)
                    || ($meta['operator_id'] ?? null) !== $request->operatorId
                    || ($meta['operator_type'] ?? null) !== $request->operatorType
                    || ($meta['request_id'] ?? null) !== $request->requestId
                    || ($meta['recovery_fingerprint'] ?? null) !== $identity->fingerprint) {
                    continue;
                }

                $approvedReason = $request->auditReasonCode();
                $history[] = [
                    'timestamp' => $event->created_at?->toIso8601String(),
                    'event' => $event->event_type,
                    'old_status' => $this->status($event->old_status),
                    'new_status' => $this->status($event->new_status),
                    'reason' => ($meta['reason'] ?? null) === $approvedReason ? $approvedReason : null,
                    'outcome' => in_array($meta['outcome'] ?? null, self::OUTCOMES, true) ? $meta['outcome'] : null,
                ];
            }

            return $history;
        } catch (Throwable) {
            // Audit history is optional and gives no authority to execute a recovery.
            return null;
        }
    }

    private function status(mixed $status): ?string
    {
        return is_string($status) ? TalktoMessageStatus::tryFrom($status)?->value : null;
    }
}
