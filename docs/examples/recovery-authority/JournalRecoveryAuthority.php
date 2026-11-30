<?php

declare(strict_types=1);

namespace App\TalktoRecovery;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Support\TalktoIncomingExceptionRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAllowance;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;

final class JournalRecoveryAuthority implements TalktoIncomingExceptionRecoveryAuthority
{
    /**
     * @param  Closure(string, TalktoRecoveryRequest, string, int): bool  $permits  Ability, request, service, canonical journal ID.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly string $journalTable,
        private readonly Closure $permits,
    ) {}

    public function connection(): Connection
    {
        return $this->db;
    }

    public function mayInspect(TalktoRecoveryRequest $request, string $service): bool
    {
        $entry = $this->entry($request, $service);

        return $entry !== null && ($this->permits)('inspectJournalRecovery', $request, $service, $entry[0]);
    }

    public function authorize(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool
    {
        $entry = $this->identityEntry($request, $identity);

        return $entry !== null
            && ($this->permits)('inspectJournalRecovery', $request, $identity->service, $entry[0])
            && ($this->permits)('executeJournalRecovery', $request, $identity->service, $entry[0]);
    }

    public function canRepeatDelivery(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, string $category): bool
    {
        return $identity->direction === 'outgoing' && match ($category) {
            'outgoing_transport' => $this->hasBusinessEvidence($request, $identity, $category, [
                'original_not_accepted', 'peer_idempotency_verified',
            ]),
            'callback_delivery' => $this->hasBusinessEvidence($request, $identity, $category, [
                'source_callback_replay_verified',
            ]),
            default => false,
        };
    }

    public function canRepeatHandling(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool
    {
        return $identity->direction === 'incoming' && $this->hasBusinessEvidence($request, $identity, 'incoming_handler', [
            'no_business_effect_verified', 'business_idempotency_verified', 'reconciliation_verified',
        ]);
    }

    public function priorWorkersStopped(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool
    {
        $data = $this->identityEntry($request, $identity)[1] ?? [];
        $fence = $data['worker_fence'] ?? null;
        $approvedEpoch = $data['approval']['fence_epoch'] ?? null;

        return is_array($fence) && is_int($approvedEpoch) && $approvedEpoch > 0
            && ($fence['epoch'] ?? null) === $approvedEpoch
            && ($fence['state'] ?? null) === 'prior_workers_excluded'
            && self::isUuid($fence['evidence_reference'] ?? null);
    }

    public function recordedHandlerException(
        TalktoRecoveryRequest $request,
        TalktoRecoveryIdentity $identity,
        int $attemptId,
        int $attemptNumber,
    ): bool {
        $data = $this->identityEntry($request, $identity)[1] ?? [];
        $witness = $data['handler_exception'] ?? null;
        $reference = $witness['evidence_reference'] ?? null;

        return $identity->direction === 'incoming' && is_array($witness)
            && $attemptId > 0 && $attemptNumber > 0
            && ($witness['attempt_id'] ?? null) === $attemptId
            && ($witness['attempt_number'] ?? null) === $attemptNumber
            && ($witness['finding'] ?? null) === 'exception_after_handler_entry'
            && self::isUuid($reference) && ($data['approval']['handler_exception_reference'] ?? null) === $reference;
    }

    public function allowance(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, bool $lock): ?TalktoRecoveryAllowance
    {
        $entry = $this->identityEntry($request, $identity, $lock);

        return $entry === null ? null : $this->approvedAllowance($request, $entry[0], $entry[1]);
    }

    public function consume(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, TalktoRecoveryAllowance $allowance): bool
    {
        $entry = $this->identityEntry($request, $identity, lock: true);
        if ($entry === null || ! $this->authorize($request, $identity)) {
            return false;
        }

        [$id, $data] = $entry;
        $current = $this->approvedAllowance($request, $id, $data);
        if ($current === null || $current->consumedBy !== null || $allowance->consumedBy !== null
            || $current->id !== $allowance->id || $current->reasonReference !== $allowance->reasonReference) {
            return false;
        }

        $data['approval']['state'] = 'consumed';
        $data['approval']['consumed_by'] = $request->requestId;
        $data['approval']['consumed_at'] = time();

        return $this->query($request, $identity->service)
            ->where('id', $id)
            ->where('meta->approval->state', 'approved')
            ->where('meta->approval->request_id', $request->requestId)
            ->update(['meta' => json_encode($data, JSON_THROW_ON_ERROR)]) === 1;
    }

    private function hasBusinessEvidence(
        TalktoRecoveryRequest $request,
        TalktoRecoveryIdentity $identity,
        string $category,
        array $findings,
    ): bool {
        $data = $this->identityEntry($request, $identity)[1] ?? [];
        $evidence = $data['business_evidence'] ?? null;
        $reference = $evidence['evidence_reference'] ?? null;

        return is_array($evidence) && ($evidence['category'] ?? null) === $category
            && in_array($evidence['finding'] ?? null, $findings, true)
            && is_int($evidence['review_expires_at'] ?? null) && $evidence['review_expires_at'] > time()
            && self::isUuid($reference) && ($data['approval']['business_evidence_reference'] ?? null) === $reference;
    }

    private function approvedAllowance(TalktoRecoveryRequest $request, int $id, array $data): ?TalktoRecoveryAllowance
    {
        $approval = $data['approval'] ?? null;
        if (! is_array($approval) || ($approval['request_id'] ?? null) !== $request->requestId
            || ($approval['actor_id'] ?? null) !== $request->operatorId
            || ($approval['actor_type'] ?? null) !== $request->operatorType
            || ($approval['reason'] ?? null) !== $request->reason
            || ! self::isUuid($approval['reason_reference'] ?? null)) {
            return null;
        }

        $consumedBy = $approval['consumed_by'] ?? null;
        $valid = match ($approval['state'] ?? null) {
            'approved' => $consumedBy === null,
            'consumed' => $consumedBy === $request->requestId,
            default => false,
        };

        return $valid ? new TalktoRecoveryAllowance('journal-'.$id, $consumedBy, $approval['reason_reference']) : null;
    }

    /** @return array{int, array}|null */
    private function identityEntry(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, bool $lock = false): ?array
    {
        if ($request->messageId !== $identity->messageId || $request->direction !== $identity->direction) {
            return null;
        }

        // Use current, locking reads throughout the claim, including under InnoDB repeatable read.
        $entry = $this->entry($request, $identity->service, $lock || $this->db->transactionLevel() !== 0);

        return ($entry[1]['fingerprint'] ?? null) === $identity->fingerprint ? $entry : null;
    }

    /** @return array{int, array}|null */
    private function entry(TalktoRecoveryRequest $request, string $service, bool $lock = false): ?array
    {
        if ($lock && ($this->db->transactionLevel() !== 1 || ! $this->db->getPdo()->inTransaction())) {
            return null;
        }

        $query = $this->query($request, $service);
        $rows = ($lock ? $query->lockForUpdate() : $query)->limit(2)->get(['id', 'service_name', 'message_id', 'event_type', 'meta']);
        if ($rows->count() !== 1) {
            return null;
        }

        $row = $rows->first();
        $id = (int) $row->id;
        // Treat SQL comparisons as candidates. Check exact values even with a case-insensitive collation.
        if ($id < 1 || (string) $id !== (string) $row->id || $row->service_name !== $service
            || $row->message_id !== $request->messageId || $row->event_type !== 'talkto_operation_control') {
            return null;
        }

        $data = json_decode($row->meta, true, flags: JSON_THROW_ON_ERROR);

        return is_array($data) && ($data['direction'] ?? null) === $request->direction ? [$id, $data] : null;
    }

    private function query(TalktoRecoveryRequest $request, string $service): Builder
    {
        return $this->db->table($this->journalTable)->useWritePdo()
            ->where('event_type', 'talkto_operation_control')
            ->where('service_name', $service)
            ->where('message_id', $request->messageId)
            ->where('meta->direction', $request->direction);
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }
}
