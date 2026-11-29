<?php

namespace Mrezdev\LaravelTalkto\Services;

use Illuminate\Database\Connection;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\TalktoHttpClient;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingHandlerRegistryContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoOutgoingTargetRegistryContract;
use Mrezdev\LaravelTalkto\Enums\TalktoDeadLetterStatus;
use Mrezdev\LaravelTalkto\Enums\TalktoMessageStatus;
use Mrezdev\LaravelTalkto\Handlers\NoopIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Handlers\SkippedIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoAttempt;
use Mrezdev\LaravelTalkto\Models\TalktoDeadLetter;
use Mrezdev\LaravelTalkto\Models\TalktoDispatchIntent;
use Mrezdev\LaravelTalkto\Models\TalktoEvent;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Pipelines\ProcessIncomingTalktoMessagePipeline;
use Mrezdev\LaravelTalkto\Pipelines\SendOutgoingTalktoMessagePipeline;
use Mrezdev\LaravelTalkto\Support\TalktoIncomingExceptionRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoIncomingRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoModelResolver;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAllowance;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Support\TalktoReliableCallbackContext;
use ReflectionClass;
use Throwable;

/** @internal Read-only recovery decisions, also used against the locked execution state. */
final class TalktoRecoveryEligibility
{
    public const MESSAGE_COLUMNS = [
        ...TalktoRecoveryIdentity::COLUMNS,
        'overall_status', 'transport_status', 'destination_receive_status', 'destination_action_status',
        'attempts', 'retry_count', 'max_attempts', 'next_attempt_at', 'next_retry_at',
        'locked_at', 'locked_by', 'sent_at', 'completed_at',
    ];

    public function __construct(
        private readonly TalktoModelResolver $models,
        private readonly TalktoCurrentServiceGuard $guard,
        private readonly TalktoRetryPolicy $policy,
        private readonly TalktoOutgoingEnvelopeBuilder $builder,
    ) {}

    public function storageCompatible(Connection $connection, TalktoRecoveryAuthority $authority): bool
    {
        // Use the real connection object, not a shared name or database URL.
        if ($authority->connection() !== $connection || ! in_array($connection->getDriverName(), ['sqlite', 'mysql'], true)) {
            return false;
        }

        $classes = [
            'message' => [$this->models->message(), TalktoMessage::class, [...self::MESSAGE_COLUMNS, 'payload', 'updated_at']],
            'attempt' => [$this->models->attempt(), TalktoAttempt::class, ['id', 'talkto_message_id', 'message_id', 'stage', 'attempt_no', 'status', 'http_status', 'error_class', 'meta', 'created_at', 'updated_at']],
            'event' => [$this->models->event(), TalktoEvent::class, ['id', 'talkto_message_id', 'message_id', 'service_name', 'event_type', 'old_status', 'new_status', 'meta', 'created_at', 'updated_at']],
            'dead_letter' => [$this->models->deadLetter(), TalktoDeadLetter::class, ['id', 'talkto_message_id', 'message_id', 'direction', 'status']],
        ];
        $tables = [];
        $schema = $connection->getSchemaBuilder();

        foreach ($classes as $type => [$resolved, $stock, $columns]) {
            if ($resolved !== $stock || config("talkto.models.{$type}", $stock) !== $stock) {
                return false;
            }

            $model = new $resolved;
            $table = $model->getTable();
            if ($model->getConnection() !== $connection || $model->getKeyName() !== 'id'
                || ! $model->getIncrementing() || $model->getKeyType() !== 'int'
                || preg_match('/^[a-zA-Z0-9_]+$/D', $table) !== 1
                || in_array($table, $tables, true)) {
                return false;
            }

            if ($type === 'dead_letter' && ! config('talkto.dead_letter.enabled', true) && ! $schema->hasTable($table)) {
                continue;
            }

            if (! $schema->hasColumns($table, $columns)) {
                return false;
            }

            $tables[] = $table;
        }

        return $this->transactionalTables($connection, $tables);
    }

    private function transactionalTables(Connection $connection, array $tables): bool
    {
        if ($connection->getDriverName() === 'sqlite') {
            return true;
        }

        $names = array_map(fn (string $table): string => $connection->getTablePrefix().$table, $tables);
        $placeholders = implode(', ', array_fill(0, count($names), '?'));
        $rows = $connection->selectFromWriteConnection(
            "select table_name from information_schema.tables where table_schema = ? and engine = 'InnoDB' and table_name in ({$placeholders})",
            [$connection->getDatabaseName(), ...$names],
        );

        return count($rows) === count($names);
    }

    public static function hasOpenTransaction(Connection $connection): bool
    {
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            return true;
        }

        foreach (DB::getConnections() as $other) {
            if ($other !== $connection && $other->transactionLevel() !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: array<string, mixed>, 1: ?TalktoRecoveryIdentity, 2: ?TalktoRecoveryAllowance, 3: ?string}
     */
    public function evaluate(
        TalktoRecoveryRequest $request,
        TalktoRecoveryAuthority $authority,
        ?TalktoMessage $message,
        bool $locked,
    ): array {
        if ($message === null || $message->message_id !== $request->messageId) {
            return [self::denied('message_not_found', [
                'message_exists' => false,
                'action' => $request->direction === 'incoming' ? 'inspect_source_delivery' : 'verify_message_identity',
            ]), null, null, null];
        }

        if (! $this->guard->owns($message)) {
            return [self::denied('wrong_service'), null, null, null];
        }

        if ($message->direction !== $request->direction) {
            return [self::denied('unsupported_direction'), null, null, null];
        }

        $identity = TalktoRecoveryIdentity::fromMessage($message);
        if (! $authority->authorize($request, $identity)) {
            return [self::denied('authorization_denied'), null, null, null];
        }

        $allowance = $authority->allowance($request, $identity, $locked);
        $context = $this->context($message, $request, $allowance);

        if ($allowance?->consumedBy !== null) {
            return [self::denied('recovery_allowance_consumed', $context), null, null, null];
        }

        $reason = $this->statusDenial($message);
        if ($reason !== null) {
            return [self::denied($reason, $context), null, null, null];
        }

        if ($context['category'] === 'destination_failure') {
            return [self::denied('destination_owns_failure', $context), null, null, null];
        }

        if ($message->idempotency_fingerprint !== TalktoMessage::idempotencyFingerprint(
            $message->direction, $message->source_service, $message->target_service, $message->command, $message->idempotency_key,
        )) {
            return [self::denied('recovery_evidence_missing', $context), null, null, null];
        }

        $incoming = $message->isIncoming();
        if ($incoming) {
            if (! TalktoDispatchClaimingService::isControlledHandlerFailure($message)
                || ! $this->hasRecordedHandlerFailure($message, $request, $identity, $authority, $locked)) {
                return [self::denied('business_outcome_uncertain', $context), null, null, null];
            }

            $category = 'incoming_handler';
        } else {
            if (! TalktoDispatchClaimingService::isControlledTransportFailure($message) || ! $this->hasTransportFailure($message, $locked)) {
                return [self::denied('recovery_evidence_missing', $context), null, null, null];
            }

            $category = $this->outgoingCategory($message);
            if ($category === null) {
                return [self::denied('recovery_evidence_missing', $context), null, null, null];
            }
        }

        $context['category'] = $category;
        $context['action'] = match ($category) {
            'incoming_handler' => 'process_original',
            'callback_delivery' => 'redeliver_callback',
            default => 'redeliver_original',
        };

        if ($this->hasConflictingDeadLetter($message, $locked)) {
            return [self::denied('conflicting_dead_letter', $context), null, null, null];
        }

        if ($allowance === null) {
            return [self::denied('recovery_allowance_missing', $context), null, null, null];
        }

        if ($request->auditReasonCode() === null && $allowance->reasonReference === null) {
            return [self::denied('audit_reason_unavailable', $context), null, null, null];
        }

        $safe = $incoming
            ? $authority instanceof TalktoIncomingRecoveryAuthority && $authority->canRepeatHandling($request, $identity)
            : $authority->canRepeatDelivery($request, $identity, $category);
        if (! $safe) {
            return [self::denied('business_outcome_uncertain', $context), null, null, null];
        }

        $context[$incoming ? 'safe_handler_execution' : 'safe_delivery'] = true;
        if (! $authority->priorWorkersStopped($request, $identity)) {
            return [self::denied('unsafe_worker_ownership', $context), null, null, null];
        }

        $context['safe_workers'] = true;
        if ($incoming && (! $this->loadPayload($message) || ! $this->validIncomingPayload($message))) {
            return [self::denied('invalid_stored_payload', $context), null, null, null];
        }

        $runtime = $incoming
            ? $this->incomingRuntime($message, ! $locked)
            : $this->runtime($message, $category === 'callback_delivery');
        if ($runtime === null) {
            if ($this->recoveryQueue() === null) {
                $context['action'] = 'configure_native_sync_recovery_connection';
            }

            return [self::denied('unsupported_runtime_configuration', $context), null, null, null];
        }

        return [['status' => 'eligible', 'eligible' => true, 'reason' => null, ...$context, 'runtime_supported' => true], $identity, $allowance, $runtime[1]];
    }

    /** @return array<string, mixed> */
    public static function denied(string $reason, array $context = []): array
    {
        return ['status' => 'denied', 'eligible' => false, 'reason' => $reason, ...$context];
    }

    /** @return array<string, mixed> */
    private function context(TalktoMessage $message, TalktoRecoveryRequest $request, ?TalktoRecoveryAllowance $allowance): array
    {
        $category = match (true) {
            $message->isIncoming() => 'business_outcome_uncertain',
            in_array($message->destination_action_status, ['failed_final', 'failed_retryable'], true) => 'destination_failure',
            default => 'outgoing_transport',
        };

        return [
            'message_exists' => true,
            'direction' => $message->direction,
            'overall_status' => $message->overall_status,
            'transport_status' => $message->transport_status,
            'destination_receive_status' => $message->destination_receive_status,
            'destination_action_status' => $message->destination_action_status,
            'active_dispatch_claim' => str_starts_with((string) $message->locked_by, 'dispatch-claim:'),
            'reliable_investigation' => TalktoReliableCallbackService::isProtected($message),
            'authority_permitted' => true,
            'allowance' => [
                'exists' => $allowance !== null,
                'consumed' => $allowance?->consumedBy !== null,
                'duplicate_request' => strtolower((string) $allowance?->consumedBy) === $request->requestId,
            ],
            'safe_delivery' => false,
            'safe_handler_execution' => false,
            'safe_workers' => false,
            'runtime_supported' => false,
            'category' => $category,
            'action' => $category === 'destination_failure' ? 'inspect_destination_handler' : 'investigate',
        ];
    }

    private function statusDenial(TalktoMessage $message): ?string
    {
        $componentStatuses = [$message->overall_status, $message->transport_status, $message->destination_receive_status, $message->destination_action_status];
        if (TalktoReliableCallbackService::isProtected($message)) {
            return 'reliable_callback_investigation_required';
        }

        if (str_starts_with((string) $message->locked_by, 'dispatch-claim:')) {
            return 'active_dispatch_claim';
        }

        if ($message->locked_by !== null || $message->locked_at !== null
            || array_intersect($componentStatuses, ['sending', 'processing', 'queued', 'waiting_to_send']) !== []) {
            return 'active_processing';
        }

        if (array_intersect($componentStatuses, ['succeeded', 'completed', 'skipped']) !== [] || $message->completed_at !== null) {
            return 'terminal_success';
        }

        if ($message->overall_status !== TalktoMessageStatus::FailedFinal->value) {
            return 'unsupported_status';
        }

        if ($message->next_retry_at !== null || $message->next_attempt_at !== null) {
            return 'active_processing';
        }

        return null;
    }

    private function hasTransportFailure(TalktoMessage $message, bool $locked): bool
    {
        $query = TalktoAttempt::query()->useWritePdo()->where('talkto_message_id', $message->id)
            ->where('message_id', $message->message_id)->where('stage', 'transport')->orderByDesc('id');
        $latest = ($locked ? $query->lockForUpdate() : $query)->first(['attempt_no', 'status', 'http_status', 'error_class']);

        return $latest !== null && (int) $latest->attempt_no > 0 && (int) $latest->attempt_no === (int) $message->getAttribute('attempts')
            && $latest->status === 'failed_final' && $latest->error_class === 'http_error'
            && (int) $latest->http_status >= 400 && (int) $latest->http_status <= 599;
    }

    private function hasRecordedHandlerFailure(
        TalktoMessage $message,
        TalktoRecoveryRequest $request,
        TalktoRecoveryIdentity $identity,
        TalktoRecoveryAuthority $authority,
        bool $locked,
    ): bool {
        $attemptNumber = (int) $message->getAttribute('attempts');
        $query = TalktoAttempt::query()->useWritePdo()->where('talkto_message_id', $message->id)
            ->where('stage', 'destination_processor')->orderByDesc('id')->limit(2);
        $attempts = ($locked ? $query->lockForUpdate() : $query)
            ->get(['id', 'message_id', 'stage', 'attempt_no', 'status', 'error_class', 'meta', 'created_at', 'updated_at']);
        $latest = $attempts->first();

        if ($latest === null || $latest->message_id !== $message->message_id || $latest->stage !== 'destination_processor'
            || $attemptNumber < 1 || (int) $latest->attempt_no !== $attemptNumber
            || ($attempts->count() > 1 && (int) $attempts[1]->attempt_no >= $attemptNumber)
            || $latest->status !== 'failed_final' || ! is_array($latest->meta)) {
            return false;
        }

        if (array_key_exists('result_meta', $latest->meta)) {
            return true;
        }

        if (! $authority instanceof TalktoIncomingExceptionRecoveryAuthority
            || ! $this->hasFinalizedExceptionEvidence($message, $latest, $locked)) {
            return false;
        }

        // Historical resolver failures used the same package records as throws
        // from inside a handler. Require independent proof of the exact attempt.
        return $authority->recordedHandlerException($request, $identity, (int) $latest->id, $attemptNumber);
    }

    private function hasFinalizedExceptionEvidence(TalktoMessage $message, TalktoAttempt $attempt, bool $locked): bool
    {
        $claim = $attempt->meta['reliable_callback_claim'] ?? null;
        $prefix = TalktoReliableCallbackService::LOCK_PREFIX;
        if (! is_string($claim) || ! str_starts_with($claim, $prefix)
            || ! Str::isUuid(substr($claim, strlen($prefix))) || array_key_exists('recovery_claim_id', $attempt->meta)
            || ! is_string($attempt->error_class) || $attempt->error_class === ''
            || ($attempt->meta['command'] ?? null) !== $message->command
            || ($attempt->meta['business_key'] ?? null) !== $message->business_key
            || ($attempt->meta['idempotency_key'] ?? null) !== $message->idempotency_key) {
            return false;
        }

        $query = TalktoEvent::query()->useWritePdo()->where('talkto_message_id', $message->id)
            ->where('message_id', $message->message_id)->whereIn('event_type', [
                'destination_processing_started', 'destination_processing_failed', 'destination_processing_succeeded',
                'incoming_command_skipped', 'reliable_callback_investigation_required',
            ])->orderByDesc('id')->limit(2);
        $events = ($locked ? $query->lockForUpdate() : $query)
            ->get(['message_id', 'service_name', 'event_type', 'old_status', 'new_status', 'meta', 'created_at']);

        if ($events->count() !== 2) {
            return false;
        }

        [$failed, $started] = [$events[0], $events[1]];
        foreach ([$failed, $started] as $event) {
            if ($event->message_id !== $message->message_id || $event->service_name !== $message->target_service
                || ($event->meta['command'] ?? null) !== $message->command
                || ($event->meta['business_key'] ?? null) !== $message->business_key || $event->created_at === null) {
                return false;
            }
        }

        return $started->event_type === 'destination_processing_started' && $started->new_status === 'processing'
            && $failed->event_type === 'destination_processing_failed' && $failed->old_status === 'processing'
            && $failed->new_status === 'failed_final' && ($failed->meta['retryable'] ?? null) === false
            && ($failed->meta['error_class'] ?? null) === $attempt->error_class
            && $attempt->created_at !== null && $attempt->updated_at !== null
            && $started->created_at >= $attempt->created_at && $failed->created_at >= $attempt->updated_at;
    }

    private function loadPayload(TalktoMessage $message): bool
    {
        $row = TalktoMessage::query()->useWritePdo()->whereKey($message->id)->first(['payload']);
        if ($row === null) {
            return false;
        }

        $message->setRawAttributes([...$message->getAttributes(), 'payload' => $row->getRawOriginal('payload')], true);

        return true;
    }

    private function validIncomingPayload(TalktoMessage $message): bool
    {
        try {
            $payload = $message->payload;

            return ($payload === null || is_array($payload))
                && ($payload !== null || in_array($message->getRawOriginal('payload'), [null, 'null'], true))
                && is_string($message->payload_hash)
                && hash_equals($message->payload_hash, app(TalktoPayloadHasher::class)->hash($payload));
        } catch (Throwable) {
            return false;
        }
    }

    private function outgoingCategory(TalktoMessage $message): ?string
    {
        $callbackCommand = (string) config('talkto.callbacks.command', 'talkto.result') ?: 'talkto.result';
        if ($message->command !== $callbackCommand && $message->parent_message_id === null
            && ! str_starts_with((string) $message->idempotency_key, 'talkto:callback:')) {
            return 'outgoing_transport';
        }

        if (! $this->loadPayload($message) || ! is_array($message->payload)) {
            return null;
        }

        $payload = $message->payload;
        if (! $this->builder->isResultCallbackMessage($message)) {
            return $message->command === $callbackCommand || isset($payload['original_message_id'])
                || str_starts_with((string) $message->idempotency_key, 'talkto:callback:') ? null : 'outgoing_transport';
        }

        if ($message->parent_message_id !== $payload['original_message_id']
            || ! in_array($payload['status'], ['succeeded', 'skipped', 'failed_final'], true)) {
            return null;
        }

        $parent = TalktoMessage::query()->useWritePdo()->where('message_id', $message->parent_message_id)
            ->first(self::MESSAGE_COLUMNS);
        if ($parent === null || ! $this->guard->ownsIncoming($parent)
            || $parent->message_id !== $message->parent_message_id || $parent->command !== $payload['original_command']
            || $parent->correlation_id !== $message->correlation_id
            || ((string) config('talkto.aliases.'.$parent->source_service, $parent->source_service)) !== $message->target_service
            || $parent->overall_status !== $payload['status'] || $parent->destination_action_status !== $payload['status']
            || $parent->locked_by !== null || $parent->locked_at !== null
            || TalktoReliableCallbackService::isProtected($parent)) {
            return null;
        }

        return 'callback_delivery';
    }

    private function hasConflictingDeadLetter(TalktoMessage $message, bool $locked): bool
    {
        $model = new TalktoDeadLetter;
        if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            return (bool) config('talkto.dead_letter.enabled', true);
        }

        $query = $model->newQuery()->useWritePdo()->where(fn ($rows) => $rows
            ->where('talkto_message_id', $message->id)->orWhere('message_id', $message->message_id))->orderBy('id')->limit(2);

        foreach (($locked ? $query->lockForUpdate() : $query)->get(['id', 'talkto_message_id', 'message_id', 'direction', 'status']) as $row) {
            if ($row->status === TalktoDeadLetterStatus::Reprocessing->value
                || ($row->talkto_message_id !== null && (int) $row->talkto_message_id !== (int) $message->id)
                || $row->message_id !== $message->message_id || $row->direction !== $message->direction) {
                return true;
            }
        }

        return false;
    }

    /** @return null|array{0: SyncQueue, 1: string} */
    public function runtime(TalktoMessage $message, bool $callback): ?array
    {
        if (config('talkto.jobs.send_message', SendTalktoMessage::class) !== SendTalktoMessage::class
            || $this->builder::class !== TalktoOutgoingEnvelopeBuilder::class || $this->policy::class !== TalktoRetryPolicy::class
            || app(SendOutgoingTalktoMessagePipeline::class)::class !== SendOutgoingTalktoMessagePipeline::class
            || app(TalktoHttpClient::class)::class !== LaravelTalktoHttpClient::class
            || app(TalktoOutgoingTargetRegistryContract::class)::class !== TalktoOutgoingTargetRegistry::class
            || $this->policy->canScheduleRetry($message) || $this->policy->finalFailureStatus($message) !== 'failed_final'
            || ($callback && ! config('talkto.callbacks.enabled', true))
            || $this->builder->isResultCallbackMessage($message) !== $callback
            || ! is_string($message->payload_hash) || preg_match('/^[a-f0-9]{64}$/D', $message->payload_hash) !== 1) {
            return null;
        }

        $route = $this->recoveryQueue();
        if ($route === null) {
            return null;
        }

        try {
            [$queue, $queueBinding] = $route;
            $binding = hash('sha256', json_encode([
                $queueBinding, $this->builder->endpointFor($message), $this->builder->timeoutFor($message),
                $this->builder->httpOptionsFor($message), config('talkto.security.signature_version'),
                config('talkto.callbacks.command'), config('talkto.callbacks.enabled'),
            ], JSON_THROW_ON_ERROR));

            return [$queue, $binding];
        } catch (Throwable) {
            return null;
        }
    }

    /** @return null|array{0: SyncQueue, 1: string, 2: TalktoReliableCallbackContext} */
    public function incomingRuntime(TalktoMessage $message, bool $handlerBoundary = true): ?array
    {
        if (! TalktoReliableCallbackService::required()
            || config('talkto.jobs.process_incoming', ProcessIncomingTalktoMessage::class) !== ProcessIncomingTalktoMessage::class
            || app(ProcessIncomingTalktoMessagePipeline::class)::class !== ProcessIncomingTalktoMessagePipeline::class
            || $this->policy::class !== TalktoRetryPolicy::class
            || $this->policy->finalFailureStatus($message) !== TalktoMessageStatus::FailedFinal->value
            || ! $this->validIncomingPayload($message)) {
            return null;
        }

        $route = $this->recoveryQueue();
        if ($route === null) {
            return null;
        }

        try {
            [$queue, $queueBinding] = $route;
            $handler = $this->controlledIncomingHandlerClass($message);
            $callbacks = app(TalktoReliableCallbackService::class);
            if ($handler === null || $callbacks::class !== TalktoReliableCallbackService::class) {
                return null;
            }

            $context = $callbacks->preflight($message, $handlerBoundary);
            if (! $this->compatibleIncomingStorage($context)) {
                return null;
            }

            $handlerBinding = app()->getBindings()[$handler]['concrete'] ?? null;
            $binding = hash('sha256', json_encode([
                $queueBinding, $handler, is_object($handlerBinding) ? spl_object_id($handlerBinding) : $handlerBinding,
                $context->configuration, $context->routing, $context->modelBindings,
                $context->sender::class, $context->factory::class, $context->outgoing::class,
            ], JSON_THROW_ON_ERROR));

            return [$queue, $binding, $context];
        } catch (Throwable) {
            return null;
        }
    }

    private function compatibleIncomingStorage(TalktoReliableCallbackContext $context): bool
    {
        [$intentClass, $intentTable] = $context->modelBindings['dispatch_intent'];
        $tables = array_column($context->modelBindings, 1);
        $schema = $context->connection->getSchemaBuilder();
        if ($intentClass !== TalktoDispatchIntent::class || count(array_unique($tables)) !== count($tables)
            || ! $schema->hasColumns($intentTable, [
                'id', 'intent_key', 'message_class', 'message_table', 'message_key_name', 'message_key', 'message_id',
                'direction', 'owner', 'purpose', 'job_class', 'queue_connection', 'queue_name', 'queue_driver',
                'available_at', 'status', 'claim_token', 'claimed_at', 'claim_expires_at', 'publication_started_at',
                'published_at', 'publication_attempts', 'last_error_code', 'created_at', 'updated_at',
            ])
            || ! $schema->hasIndex($intentTable, ['intent_key'], 'unique')
            || ! $this->transactionalTables($context->connection, [$intentTable])) {
            return false;
        }

        if ($context->routing['queue_driver'] !== 'database') {
            return true;
        }

        $name = $context->routing['queue_connection'];
        $queue = Queue::connection($name);
        $table = config("queue.connections.{$name}.table", 'jobs');

        return $queue instanceof DatabaseQueue && $queue::class === DatabaseQueue::class && is_string($table)
            && $queue->getDatabase()->getSchemaBuilder()->hasColumns($table, [
                'id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at',
            ]);
    }

    public function controlledIncomingHandlerClass(TalktoMessage $message): ?string
    {
        $resolver = app(TalktoIncomingCommandResolver::class);
        $registry = app(TalktoIncomingHandlerRegistryContract::class);
        if ($resolver::class !== TalktoIncomingCommandResolver::class || $registry::class !== TalktoIncomingHandlerRegistry::class) {
            return null;
        }

        $registered = $registry->all()[$message->command] ?? null;
        $handler = is_string($registered) && $registered !== ''
            ? $registered
            : ($resolver->commandConfig($message)['handler'] ?? null);

        return is_string($handler) && is_a($handler, TalktoIncomingCommandHandler::class, true)
            && ! in_array($handler, [NoopIncomingCommandHandler::class, SkippedIncomingCommandHandler::class], true)
            && (new ReflectionClass($handler))->isInstantiable()
            ? $handler
            : null;
    }

    /** @return null|array{0: SyncQueue, 1: array} */
    private function recoveryQueue(): ?array
    {
        $connections = config('queue.connections');
        if (! is_array($connections)) {
            return null;
        }

        // Use a named connection directly. Ordinary dispatch keeps Laravel's configured default.
        $requested = config('talkto.recovery.queue_connection');
        $default = config('queue.default');
        $names = $requested !== null
            ? [$requested]
            : array_unique([...(is_string($default) ? [$default] : []), 'sync', ...array_keys($connections)]);

        foreach ($names as $name) {
            if (! is_string($name) || preg_match('/^[A-Za-z0-9_-]+$/D', $name) !== 1) {
                continue;
            }

            $configuration = $connections[$name] ?? null;
            if (! is_array($configuration) || ($configuration['driver'] ?? null) !== 'sync') {
                continue;
            }

            try {
                $queue = Queue::connection($name);
                if ($queue instanceof SyncQueue && $queue::class === SyncQueue::class && $queue->getConnectionName() === $name) {
                    return [$queue, [$name, $configuration]];
                }
            } catch (Throwable) {
                // A configured connector is not necessarily Laravel's native synchronous queue.
            }
        }

        return null;
    }
}
