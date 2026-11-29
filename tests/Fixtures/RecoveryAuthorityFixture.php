<?php

namespace Mrezdev\LaravelTalkto\Tests\Fixtures;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;
use Mrezdev\LaravelTalkto\Models\TalktoAttempt;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Support\TalktoIncomingExceptionRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoModelResolver;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAllowance;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use RuntimeException;

final class RecoveryAuthorityFixture implements TalktoIncomingExceptionRecoveryAuthority
{
    public const TABLE = 'host_recovery_allowances';

    public string $operatorId = 'recovery-operator';

    public string $operatorType = 'service';

    public bool $inspectionAllowed = true;

    public bool $authorized = true;

    public bool $rejectInTransaction = false;

    public bool $safeDelivery = true;

    public bool $safeHandling = true;

    public bool $workersStopped = true;

    public bool $failOnConsume = false;

    public function __construct(private readonly Connection $database) {}

    public static function install(): self
    {
        $messageClass = app(TalktoModelResolver::class)->message();
        $connection = (new $messageClass)->getConnection();
        $storage = [
            'talkto.database.connection' => config('talkto.database.connection'),
            'talkto.database.tables.events' => config('talkto.database.tables.events'),
        ];

        // Use the existing schema as host-owned storage that package pruning never selects.
        config(['talkto.database.connection' => $connection->getName(), 'talkto.database.tables.events' => self::TABLE]);
        try {
            (require dirname(__DIR__, 2).'/database/migrations/2026_06_13_000003_create_talkto_events_table.php')->up();
        } finally {
            config($storage);
        }

        return new self($connection);
    }

    public function connection(): Connection
    {
        return $this->database;
    }

    public function seed(TalktoMessage $message): int
    {
        if ($this->row($message) !== null) {
            throw new LogicException('The fixture must not re-enroll a message.');
        }

        $identity = TalktoRecoveryIdentity::fromMessage($message);

        return $this->database->table(self::TABLE)->insertGetId([
            'message_id' => $identity->messageId,
            'service_name' => $identity->service,
            'event_type' => 'host_recovery_allowance',
            'new_status' => 'unused',
            'meta' => json_encode(['fingerprint' => $identity->fingerprint], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function row(TalktoMessage $message): ?object
    {
        return $this->database->table(self::TABLE)->where('message_id', $message->message_id)->first();
    }

    public function recordHandlerException(TalktoMessage $message, TalktoAttempt $attempt): void
    {
        $row = $this->row($message);
        if ($row === null || (int) $attempt->talkto_message_id !== (int) $message->getKey()
            || $attempt->message_id !== $message->message_id) {
            throw new LogicException('The fixture requires an enrolled message and its witnessed handler attempt.');
        }

        $meta = json_decode($row->meta, true, flags: JSON_THROW_ON_ERROR);
        $meta['handler_exception'] = [
            'attempt_id' => (int) $attempt->getKey(),
            'attempt_number' => (int) $attempt->attempt_no,
        ];
        $this->database->table(self::TABLE)->where('id', $row->id)->update([
            'meta' => json_encode($meta, JSON_THROW_ON_ERROR),
        ]);
    }

    public function approveReason(TalktoMessage $message, TalktoRecoveryRequest $request): string
    {
        $row = $this->row($message);
        $meta = json_decode($row->meta, true, flags: JSON_THROW_ON_ERROR);
        $reference = (string) Str::uuid();
        $meta['reason_approval'] = [
            'reference' => $reference,
            'request_id' => $request->requestId,
            'operator_id' => $request->operatorId,
            'operator_type' => $request->operatorType,
            'reason' => $request->reason,
        ];
        $this->database->table(self::TABLE)->where('id', $row->id)
            ->update(['meta' => json_encode($meta, JSON_THROW_ON_ERROR)]);

        return $reference;
    }

    public function mayInspect(TalktoRecoveryRequest $request, string $service): bool
    {
        return $this->inspectionAllowed && $this->matchesOperator($request);
    }

    public function authorize(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool
    {
        return $this->authorized && $this->matchesOperator($request)
            && $request->messageId === $identity->messageId && $request->direction === $identity->direction
            && (! $this->rejectInTransaction || $this->database->transactionLevel() === 0);
    }

    public function canRepeatDelivery(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, string $category): bool
    {
        return $this->safeDelivery && in_array($category, ['outgoing_transport', 'callback_delivery'], true);
    }

    public function canRepeatHandling(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool
    {
        return $this->safeHandling && $identity->direction === 'incoming';
    }

    public function recordedHandlerException(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, int $attemptId, int $attemptNumber): bool
    {
        $row = $this->database->table(self::TABLE)->where('message_id', $identity->messageId)
            ->where('service_name', $identity->service)->first();
        if ($row === null) {
            return false;
        }

        $meta = json_decode($row->meta, true, flags: JSON_THROW_ON_ERROR);

        return ($meta['fingerprint'] ?? null) === $identity->fingerprint
            && ($meta['handler_exception']['attempt_id'] ?? null) === $attemptId
            && ($meta['handler_exception']['attempt_number'] ?? null) === $attemptNumber;
    }

    public function priorWorkersStopped(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool
    {
        return $this->workersStopped;
    }

    public function allowance(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, bool $lock): ?TalktoRecoveryAllowance
    {
        $query = $this->database->table(self::TABLE)->where('message_id', $identity->messageId)
            ->where('service_name', $identity->service);
        $row = $lock ? $query->lockForUpdate()->first() : $query->first();

        if ($row === null) {
            return null;
        }

        $meta = json_decode($row->meta, true, flags: JSON_THROW_ON_ERROR);
        if ($meta['fingerprint'] !== $identity->fingerprint) {
            return null;
        }

        $approval = $meta['reason_approval'] ?? [];
        $reference = ($approval['request_id'] ?? null) === $request->requestId
            && ($approval['operator_id'] ?? null) === $request->operatorId
            && ($approval['operator_type'] ?? null) === $request->operatorType
            && ($approval['reason'] ?? null) === $request->reason
            ? $approval['reference']
            : null;

        return new TalktoRecoveryAllowance((string) $row->id, $meta['consumed_by'] ?? null, $reference);
    }

    public function consume(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, TalktoRecoveryAllowance $allowance): bool
    {
        $query = $this->database->table(self::TABLE)->where('id', $allowance->id);
        $meta = json_decode($query->first()->meta, true, flags: JSON_THROW_ON_ERROR);
        $updated = $query
            ->where('new_status', 'unused')
            ->update([
                'new_status' => 'consumed',
                'meta' => json_encode([...$meta, 'consumed_by' => $request->requestId], JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

        if ($this->failOnConsume) {
            throw new RuntimeException('Synthetic allowance write failure.');
        }

        return $updated === 1;
    }

    private function matchesOperator(TalktoRecoveryRequest $request): bool
    {
        return $request->operatorId === $this->operatorId && $request->operatorType === $this->operatorType;
    }
}
