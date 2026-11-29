<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\IncomingCommandResultContract;
use Mrezdev\LaravelTalkto\Contracts\ResultCallbackReceiverContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Pipelines\ReceiveIncomingTalktoMessagePipeline;
use Mrezdev\LaravelTalkto\Services\TalktoDispatchClaimingService;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;
use Mrezdev\LaravelTalkto\Services\TalktoMessageRecoveryService;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory;
use Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher;
use Mrezdev\LaravelTalkto\Services\TalktoPruningService;
use Mrezdev\LaravelTalkto\Services\TalktoRecoveryEligibility;
use Mrezdev\LaravelTalkto\Services\TalktoReliableCallbackService;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoSignatureVerifier;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchTestHooks;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;

beforeEach(function (): void {
    ControlledIncomingRecoveryHandler::$calls = 0;
    ControlledIncomingRecoveryHandler::$outcome = 'failed';
    config([
        'talkto.service' => 'recovery-destination',
        'talkto.callbacks.enabled' => true,
        'talkto.callbacks.auto_dispatch' => true,
        'talkto.callbacks.reliable.enabled' => true,
        'talkto.dispatch_intents.enabled' => true,
        'talkto.dispatch_intents.publish_after_commit' => true,
        'talkto.retry.incoming_enabled' => true,
        'talkto.recovery.queue_connection' => 'sync',
        'talkto.incoming.recovery-source' => [
            'secret' => 'synthetic-incoming-recovery-test-key',
            'allowed_commands' => ['inventory.command' => ['handler' => ControlledIncomingRecoveryHandler::class]],
        ],
        'talkto.incoming.recovery-destination' => [
            'secret' => 'synthetic-incoming-recovery-test-key',
            'allowed_commands' => ['talkto.result' => ['driver' => 'none']],
        ],
        'talkto.outgoing.recovery-source' => ['url' => 'https://source.invalid', 'secret' => 'synthetic-incoming-recovery-test-key'],
        'talkto.outgoing.recovery-destination' => ['url' => 'https://destination.invalid', 'secret' => 'synthetic-incoming-recovery-test-key'],
        'queue.default' => 'database',
        'queue.connections.database' => [
            'driver' => 'database', 'connection' => 'sqlite', 'table' => 'jobs',
            'queue' => 'handler-recovery', 'retry_after' => 90, 'after_commit' => false,
        ],
    ]);
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    expect($this->artisan('migrate')->run())->toBe(0);
    (require __DIR__.'/../../database/dispatch-intents/2026_10_28_000001_create_talkto_dispatch_intents_table.php')->up();
    Schema::create('jobs', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
});

afterEach(function (): void {
    TalktoDispatchTestHooks::reset();
    DB::purge('incoming_recovery_source');
});

test('controlled recovery runs the original failed handler once and sends its genuine result on the ordinary callback queue', function (bool $databaseException): void {
    if ($databaseException) {
        ControlledIncomingRecoveryHandler::$outcome = 'missing_column';
        config(['talkto.dead_letter.enabled' => false]);
    }

    config(['database.connections.incoming_recovery_source' => config('database.connections.sqlite')]);
    incomingRecoverySource(function (): void {
        foreach (glob(__DIR__.'/../../database/migrations/*.php') as $migration) {
            (require $migration)->up();
        }
    });

    Http::fake(function (ClientRequest $request) {
        if ($request['command'] === 'talkto.result') {
            return incomingRecoverySource(fn () => Http::response(app(ResultCallbackReceiverContract::class)->receiveResult($request->data(), $request->headers())));
        }

        $original = Request::create('/api/talkto/receive', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $request->body());
        foreach ($request->headers() as $header => $values) {
            $original->headers->set($header, $values);
        }

        $sourceService = config('talkto.service');
        $sourceConnection = config('talkto.database.connection');
        config(['talkto.service' => 'recovery-destination', 'talkto.database.connection' => null]);
        try {
            $response = app(ReceiveIncomingTalktoMessagePipeline::class)->receive($original, app(TalktoSignatureVerifier::class));

            return Http::response($response->getData(true), $response->getStatusCode());
        } finally {
            config(['talkto.service' => $sourceService, 'talkto.database.connection' => $sourceConnection]);
        }
    });
    $messageId = incomingRecoverySource(function (): string {
        $source = app(TalktoOutgoingMessageFactory::class)->create('recovery-destination', 'inventory.command', ['sku' => 'fixture-item'], [
            'message_id' => 'recover-original-incoming',
            'correlation_id' => 'handler-recovery-correlation',
            'parent_message_id' => 'originating-workflow',
            'business_key' => 'sample-order',
            'idempotency_key' => 'handler-test-key',
        ]);
        (new SendTalktoMessage($source->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));

        return $source->message_id;
    });

    incomingRecoveryRunOrdinaryJob();
    incomingRecoveryRunOrdinaryJob();
    $incoming = TalktoMessage::query()->where('message_id', $messageId)->sole();
    $sourceRow = DB::connection('incoming_recovery_source')->table('talkto_messages')->where('message_id', $messageId);
    $ordinaryCalls = $databaseException ? (int) $incoming->max_attempts : 1;
    for ($attemptNo = 1; $attemptNo < $ordinaryCalls; $attemptNo++) {
        expect($incoming->overall_status)->toBe('failed_retryable')
            ->and($sourceRow->value('overall_status'))->toBe('failed_retryable');
        $this->travelTo($incoming->next_retry_at->copy()->addSecond());
        $this->artisan('talkto:retry-failed', ['--direction' => 'incoming', '--limit' => 1])->assertExitCode(0);
        incomingRecoveryRunOrdinaryJob();
        incomingRecoveryRunOrdinaryJob();
        $incoming->refresh();
    }

    expect($sourceRow->value('overall_status'))->toBe('failed_final')
        ->and($incoming->overall_status)->toBe('failed_final')
        ->and($incoming->destination_action_status)->toBe('failed_final')
        ->and($incoming->getAttribute('attempts'))->toBe($ordinaryCalls)
        ->and(ControlledIncomingRecoveryHandler::$calls)->toBe($ordinaryCalls);

    $identity = TalktoRecoveryIdentity::fromMessage($incoming);
    $payload = $incoming->getRawOriginal('payload');
    $oldAttempts = $incoming->attempts()->orderBy('id')->get();
    $oldAttemptRows = $oldAttempts->map->getRawOriginal()->all();
    $initialCallback = TalktoMessage::query()->where('direction', 'outgoing')->where('parent_message_id', $messageId)->orderByDesc('id')->firstOrFail();
    $authority = incomingRecoveryAuthority($incoming);
    $service = app(TalktoMessageRecoveryService::class);
    $request = incomingRecoveryRequest($incoming);
    $eventCount = $incoming->events()->count();

    if ($databaseException) {
        $failedAttempt = $oldAttempts->last();
        expect($failedAttempt->status)->toBe('failed_final')
            ->and($failedAttempt->error_class)->toBe(QueryException::class)
            ->and($failedAttempt->meta)->not->toHaveKey('result_meta')
            ->and($initialCallback->payload)->toMatchArray([
                'status' => 'failed_final',
                'error_class' => QueryException::class,
            ])
            ->and($initialCallback->payload['meta'])->toMatchArray(['unexpected_exception' => true, 'source' => 'handler_exception'])
            ->and($service->inspect($request))->toMatchArray(['eligible' => false, 'reason' => 'business_outcome_uncertain']);
        $authority->recordHandlerException($incoming, $failedAttempt);
    }

    ControlledIncomingRecoveryHandler::$outcome = $databaseException ? 'fixed_column' : 'fixed';
    expect($service->inspect($request))->toMatchArray(['eligible' => true, 'category' => 'incoming_handler'])
        ->and($incoming->events()->count())->toBe($eventCount)
        ->and(ControlledIncomingRecoveryHandler::$calls)->toBe($ordinaryCalls);

    $dispatchToken = null;
    TalktoDispatchTestHooks::set('dispatch.before_queue', function (array $context) use ($incoming, $authority, &$dispatchToken): void {
        $dispatchToken = $context['claim_id'];
        expect($incoming->getConnection()->transactionLevel())->toBe(0)
            ->and($authority->row($incoming)->new_status)->toBe('consumed')
            ->and($incoming->fresh()->locked_by)->toBe($dispatchToken);
        (new ProcessIncomingTalktoMessage($incoming->id))->handle();
    });
    TalktoDispatchTestHooks::set('reliable_callback.before_handler', function () use ($incoming, &$dispatchToken): void {
        $latest = $incoming->attempts()->orderByDesc('id')->firstOrFail();
        $marker = TalktoReliableCallbackService::controlledProcessingClaim($dispatchToken);
        expect($incoming->getConnection()->transactionLevel())->toBe(0)
            ->and($incoming->fresh()->locked_by)->toBe($marker)
            ->and($latest->meta)->toMatchArray(['recovery_claim_id' => $dispatchToken, 'reliable_callback_claim' => $marker]);
        $runtime = app(TalktoRecoveryEligibility::class)->incomingRuntime($incoming->fresh());
        expect($runtime)->not->toBeNull();
        ProcessIncomingTalktoMessage::forControlledRecovery($incoming->id, $dispatchToken, TalktoRecoveryIdentity::fromMessage($incoming)->fingerprint, $runtime[1])->handle();
    });
    expect($service->recover($request))->toMatchArray(['status' => 'completed', 'reason' => 'handler_completed', 'category' => 'incoming_handler'])
        ->and(config('queue.default'))->toBe('database')
        ->and($sourceRow->value('overall_status'))->toBe('failed_final')
        ->and(ControlledIncomingRecoveryHandler::$calls)->toBe($ordinaryCalls + 1);

    $incoming->refresh();
    $attempts = $incoming->attempts()->orderBy('id')->get();
    expect(TalktoRecoveryIdentity::fromMessage($incoming)->fingerprint)->toBe($identity->fingerprint)
        ->and($incoming->getRawOriginal('payload'))->toBe($payload)
        ->and($incoming->overall_status)->toBe('succeeded')
        ->and($incoming->retry_count)->toBe($ordinaryCalls - 1)
        ->and($incoming->locked_by)->toBeNull()
        ->and($attempts)->toHaveCount($ordinaryCalls + 1)
        ->and($attempts->take($ordinaryCalls)->map->getRawOriginal()->all())->toBe($oldAttemptRows)
        ->and($attempts[$ordinaryCalls]->meta)->toMatchArray(['result' => ['changed' => true], 'recovery_claim_id' => $dispatchToken]);

    $callback = TalktoMessage::query()->where('direction', 'outgoing')->where('parent_message_id', $messageId)->orderByDesc('id')->firstOrFail();
    expect($callback->message_id)->not->toBe($initialCallback->message_id)
        ->and($callback->payload)->toMatchArray(['original_message_id' => $messageId, 'status' => 'succeeded', 'result' => ['changed' => true]])
        ->and($incoming->events()->where('event_type', 'message_recovery_completed')->sole()->service_name)->toBe('recovery-destination')
        ->and($incoming->events()->where('event_type', 'message_recovery_authorized')->sole()->service_name)->toBe('recovery-destination');

    incomingRecoveryRunOrdinaryJob();
    expect($sourceRow->value('overall_status'))->toBe('completed')
        ->and($service->recover($request))->toMatchArray(['reason' => 'recovery_allowance_consumed'])
        ->and($service->recover(incomingRecoveryRequest($incoming)))->toMatchArray(['reason' => 'recovery_allowance_consumed']);
    $builder = app(TalktoResultCallbackEnvelopeBuilder::class);
    $failure = $builder->buildEnvelope($incoming, TalktoIncomingCommandResult::failedFinal('Earlier business failure.'));
    $headers = $builder->buildHeaders($failure);
    expect(incomingRecoverySource(fn () => app(ResultCallbackReceiverContract::class)->receiveResult($failure, $headers)))
        ->toMatchArray(['accepted' => true, 'status' => 'stale_ignored'])
        ->and($sourceRow->value('overall_status'))->toBe('completed')
        ->and(ControlledIncomingRecoveryHandler::$calls)->toBe($ordinaryCalls + 1);
})->with(['explicit final result' => false, 'finalized database exception' => true]);

test('incoming recovery requires independent proof, retained evidence and a reliable runtime', function (string $case, string $reason): void {
    $incoming = incomingRecoveryFailedMessage();
    $authority = incomingRecoveryAuthority($incoming);
    match ($case) {
        'business' => $authority->safeHandling = false,
        'worker' => $authority->workersStopped = false,
        'legacy' => config(['talkto.callbacks.reliable.enabled' => false]),
        'storage' => config(['talkto.database.tables.dispatch_intents' => 'missing_intents']),
        'payload' => $incoming->forceFill(['payload' => ['sku' => 'changed']])->save(),
        'protected' => $incoming->forceFill(['locked_at' => now(), 'locked_by' => TalktoReliableCallbackService::LOCK_PREFIX.Str::uuid()])->save(),
        'attempt' => $incoming->attempts()->delete(),
    };
    $service = app(TalktoMessageRecoveryService::class);
    $request = incomingRecoveryRequest($incoming);
    expect($service->inspect($request))->toMatchArray(['eligible' => false, 'reason' => $reason])
        ->and($service->recover($request))->toMatchArray(['status' => 'denied', 'reason' => $reason])
        ->and($authority->row($incoming)->new_status)->toBe('unused')
        ->and(ControlledIncomingRecoveryHandler::$calls)->toBe(1);
})->with([
    'no business safety' => ['business', 'business_outcome_uncertain'],
    'no worker safety' => ['worker', 'unsafe_worker_ownership'],
    'legacy handler configuration' => ['legacy', 'unsupported_runtime_configuration'],
    'missing reliable storage' => ['storage', 'unsupported_runtime_configuration'],
    'changed payload' => ['payload', 'invalid_stored_payload'],
    'protected reliable processing' => ['protected', 'reliable_callback_investigation_required'],
    'pruned failure attempt' => ['attempt', 'business_outcome_uncertain'],
]);

test('finalized incoming exception recovery fails closed when evidence or authority is incomplete', function (string $case, string $reason): void {
    ControlledIncomingRecoveryHandler::$outcome = 'missing_column';
    if ($case === 'resolver') {
        app()->bind(ControlledIncomingRecoveryHandler::class, fn () => DB::select('select unavailable_inventory_column from jobs'));
    }
    if ($case === 'legacy_history') {
        config(['talkto.callbacks.reliable.enabled' => false]);
    }

    $incoming = incomingRecoveryFailedMessage(1);
    app()->offsetUnset(ControlledIncomingRecoveryHandler::class);
    config(['talkto.callbacks.reliable.enabled' => true]);

    $attempt = $incoming->attempts()->sole();
    expect($incoming->overall_status)->toBe('failed_final')
        ->and($attempt->status)->toBe('failed_final')
        ->and($attempt->error_class)->toBe(QueryException::class)
        ->and($attempt->meta)->not->toHaveKey('result_meta');
    $authority = RecoveryAuthorityFixture::install();
    if ($case !== 'allowance') {
        $authority->seed($incoming);
        if ($case !== 'resolver') {
            $proofAttempt = clone $attempt;
            if ($case === 'proof') {
                $proofAttempt->attempt_no = 2;
            }
            $authority->recordHandlerException($incoming, $proofAttempt);
        }
    }
    if ($case !== 'authority') {
        app()->instance(TalktoRecoveryAuthority::class, $authority);
    }

    match ($case) {
        'message' => $attempt->forceFill(['message_id' => 'other-message'])->save(),
        'attempt' => $attempt->forceFill(['attempt_no' => 2])->save(),
        'stage' => $attempt->forceFill(['stage' => 'transport'])->save(),
        'event' => $incoming->events()->where('event_type', 'destination_processing_failed')->delete(),
        'start' => $incoming->events()->where('event_type', 'destination_processing_started')->delete(),
        'success' => $incoming->forceFill(['destination_action_status' => 'succeeded'])->save(),
        'investigation' => $incoming->forceFill(['locked_at' => now(), 'locked_by' => TalktoReliableCallbackService::LOCK_PREFIX.Str::uuid()])->save(),
        'business' => $authority->safeHandling = false,
        'worker' => $authority->workersStopped = false,
        'runtime' => config(['talkto.callbacks.reliable.enabled' => false]),
        default => null,
    };

    ControlledIncomingRecoveryHandler::$outcome = 'fixed_column';
    $service = app(TalktoMessageRecoveryService::class);
    $request = incomingRecoveryRequest($incoming);
    expect($service->inspect($request))->toMatchArray(['eligible' => false, 'reason' => $reason])
        ->and($service->recover($request))->toMatchArray(['status' => 'denied', 'reason' => $reason])
        ->and($authority->row($incoming)?->new_status)->toBe($case === 'allowance' ? null : 'unused')
        ->and(ControlledIncomingRecoveryHandler::$calls)->toBe($case === 'resolver' ? 0 : 1);
})->with([
    'resolver throws the same database exception' => ['resolver', 'business_outcome_uncertain'],
    'historical legacy failure' => ['legacy_history', 'business_outcome_uncertain'],
    'attempt belongs to another message' => ['message', 'business_outcome_uncertain'],
    'attempt number differs from the message' => ['attempt', 'business_outcome_uncertain'],
    'wrong attempt stage' => ['stage', 'business_outcome_uncertain'],
    'proof belongs to another attempt' => ['proof', 'business_outcome_uncertain'],
    'pruned failure event' => ['event', 'business_outcome_uncertain'],
    'pruned processing admission event' => ['start', 'business_outcome_uncertain'],
    'conflicting success' => ['success', 'terminal_success'],
    'reliable investigation marker' => ['investigation', 'reliable_callback_investigation_required'],
    'no authority' => ['authority', 'authorization_required'],
    'no allowance or attestation' => ['allowance', 'business_outcome_uncertain'],
    'no business safety' => ['business', 'business_outcome_uncertain'],
    'no worker safety' => ['worker', 'unsafe_worker_ownership'],
    'reliable runtime disabled' => ['runtime', 'unsupported_runtime_configuration'],
]);

test('a controlled handler that asks to retry records a real final failure without another schedule', function (): void {
    $incoming = incomingRecoveryFailedMessage();
    $authority = incomingRecoveryAuthority($incoming);
    $jobsBefore = DB::table('jobs')->count();
    ControlledIncomingRecoveryHandler::$outcome = 'retryable';
    $service = app(TalktoMessageRecoveryService::class);
    $request = incomingRecoveryRequest($incoming);
    expect($service->recover($request))->toMatchArray(['status' => 'failed', 'reason' => 'handler_failed']);

    $incoming->refresh();
    $attempt = $incoming->attempts()->orderByDesc('id')->firstOrFail();
    $callback = TalktoMessage::query()->where('parent_message_id', $incoming->message_id)->orderByDesc('id')->firstOrFail();
    expect($incoming->overall_status)->toBe('failed_final')
        ->and($incoming->next_retry_at)->toBeNull()
        ->and($incoming->next_attempt_at)->toBeNull()
        ->and($incoming->retry_count)->toBe(0)
        ->and($attempt->status)->toBe('failed_final')
        ->and($attempt->error_message)->toBe('Handler reported a temporary error.')
        ->and($callback->payload)->toMatchArray(['status' => 'failed_final', 'retryable' => false])
        ->and(DB::table('jobs')->count())->toBe($jobsBefore + 1)
        ->and($authority->row($incoming)->new_status)->toBe('consumed')
        ->and($service->recover($request))->toMatchArray(['reason' => 'recovery_allowance_consumed'])
        ->and(ControlledIncomingRecoveryHandler::$calls)->toBe(2);
});

test('reliable runtime drift at queue processing does not start the controlled handler or use legacy processing', function (): void {
    $incoming = incomingRecoveryFailedMessage();
    $authority = incomingRecoveryAuthority($incoming);
    Queue::before(function (): void {
        config(['talkto.callbacks.reliable.enabled' => false]);
    });
    $service = app(TalktoMessageRecoveryService::class);
    expect($service->recover(incomingRecoveryRequest($incoming)))->toMatchArray(['status' => 'investigation_required'])
        ->and($incoming->fresh()->locked_by)->toStartWith(TalktoDispatchClaimingService::CONTROLLED_RECOVERY_PREFIX)
        ->and($incoming->fresh()->overall_status)->toBe('failed_final')
        ->and($incoming->attempts()->count())->toBe(1)
        ->and($authority->row($incoming)->new_status)->toBe('consumed')
        ->and(ControlledIncomingRecoveryHandler::$calls)->toBe(1);
    (new ProcessIncomingTalktoMessage($incoming->id))->handle();
    expect(ControlledIncomingRecoveryHandler::$calls)->toBe(1);
});

test('uncertain controlled handler outcomes preserve ownership and suppress repeated work', function (string $failure): void {
    $incoming = incomingRecoveryFailedMessage();
    $authority = incomingRecoveryAuthority($incoming);
    $callbackCount = TalktoMessage::query()->where('direction', 'outgoing')->count();
    ControlledIncomingRecoveryHandler::$outcome = $failure === 'exception' ? 'exception' : 'fixed';
    if ($failure === 'persistence') {
        TalktoDispatchTestHooks::set('reliable_callback.result_persisted', static fn () => throw new RuntimeException('Synthetic callback persistence failure.'));
    }
    $service = app(TalktoMessageRecoveryService::class);
    $request = incomingRecoveryRequest($incoming);
    $result = $service->recover($request);

    $incoming->refresh();
    $attempt = $incoming->attempts()->orderByDesc('id')->firstOrFail();
    expect($result)->toMatchArray(['status' => 'investigation_required'])
        ->and($incoming->locked_by)->toBe(TalktoReliableCallbackService::controlledProcessingClaim($result['claim_id']))
        ->and($incoming->overall_status)->toBe('processing')
        ->and($attempt->status)->toBe('processing')
        ->and($attempt->meta['recovery_claim_id'])->toBe($result['claim_id'])
        ->and(TalktoMessage::query()->where('direction', 'outgoing')->count())->toBe($callbackCount)
        ->and($authority->row($incoming)->new_status)->toBe('consumed');

    config(['talkto.callbacks.reliable.enabled' => false]);
    $this->travel(10)->days();
    expect(app(TalktoPruningService::class)->prune('all', 1, 100, false)['totals']['deleted'])->toBeGreaterThan(0)
        ->and($incoming->fresh()->locked_by)->not->toBeNull()
        ->and($service->recover($request))->toMatchArray(['reason' => 'recovery_allowance_consumed']);
    (new ProcessIncomingTalktoMessage($incoming->id))->handle();
    expect(ControlledIncomingRecoveryHandler::$calls)->toBe(2);
})->with(['exception', 'persistence']);

test('a controlled handler cannot finalize its result after a different reliable owner takes the row', function (): void {
    $incoming = incomingRecoveryFailedMessage();
    $authority = incomingRecoveryAuthority($incoming);
    ControlledIncomingRecoveryHandler::$outcome = 'fixed';
    $newOwner = TalktoReliableCallbackService::CONTROLLED_LOCK_PREFIX.Str::uuid();
    TalktoDispatchTestHooks::set('reliable_callback.after_handler', function () use ($incoming, $newOwner): void {
        $incoming->fresh()->forceFill(['locked_by' => $newOwner])->save();
    });

    $service = app(TalktoMessageRecoveryService::class);
    expect($service->recover(incomingRecoveryRequest($incoming)))->toMatchArray(['status' => 'investigation_required'])
        ->and($incoming->fresh()->locked_by)->toBe($newOwner)
        ->and($incoming->fresh()->overall_status)->toBe('processing')
        ->and($authority->row($incoming)->new_status)->toBe('consumed')
        ->and(TalktoMessage::query()->where('direction', 'outgoing')->count())->toBe(1);
});

function incomingRecoveryFailedMessage(int $maxAttempts = 4): TalktoMessage
{
    $payload = ['sku' => 'fixture-item'];
    $incoming = TalktoMessage::query()->create([
        'message_id' => 'failed-real-incoming-handler',
        'direction' => 'incoming',
        'source_service' => 'recovery-source',
        'target_service' => 'recovery-destination',
        'command' => 'inventory.command',
        'correlation_id' => 'incoming-recovery-correlation',
        'business_key' => 'test-work-order',
        'idempotency_key' => 'test-incoming-identity',
        'payload' => $payload,
        'payload_hash' => app(TalktoPayloadHasher::class)->hash($payload),
        'destination_receive_status' => 'received',
        'destination_action_status' => 'queued',
        'overall_status' => 'queued',
        'max_attempts' => $maxAttempts,
    ]);
    (new ProcessIncomingTalktoMessage($incoming->id))->handle();

    return $incoming->refresh();
}

function incomingRecoveryAuthority(TalktoMessage $message): RecoveryAuthorityFixture
{
    $authority = RecoveryAuthorityFixture::install();
    $authority->seed($message);
    app()->instance(TalktoRecoveryAuthority::class, $authority);

    return $authority;
}

function incomingRecoveryRequest(TalktoMessage $message): TalktoRecoveryRequest
{
    return new TalktoRecoveryRequest($message->message_id, 'incoming', 'recovery-operator', 'service', 'handler_safety_verified', (string) Str::uuid());
}

function incomingRecoveryRunOrdinaryJob(): void
{
    $job = Queue::connection('database')->pop('handler-recovery');
    expect($job)->not->toBeNull();
    $job->fire();
    $job->delete();
}

function incomingRecoverySource(Closure $operation): mixed
{
    config(['talkto.service' => 'recovery-source', 'talkto.database.connection' => 'incoming_recovery_source']);
    try {
        return $operation();
    } finally {
        config(['talkto.service' => 'recovery-destination', 'talkto.database.connection' => null]);
    }
}

final class ControlledIncomingRecoveryHandler implements TalktoIncomingCommandHandler
{
    public static int $calls = 0;

    public static string $outcome = 'failed';

    public function handle(TalktoMessage $message): IncomingCommandResultContract
    {
        self::$calls++;

        return match (self::$outcome) {
            'fixed' => TalktoIncomingCommandResult::succeeded(['changed' => true]),
            'missing_column', 'fixed_column' => $this->lookupInventory(),
            'retryable' => TalktoIncomingCommandResult::failedRetryable('Handler reported a temporary error.'),
            'exception' => throw new RuntimeException('Synthetic unknown handler outcome.'),
            default => TalktoIncomingCommandResult::failedFinal('Handler prerequisites were missing.'),
        };
    }

    private function lookupInventory(): IncomingCommandResultContract
    {
        DB::select(self::$outcome === 'missing_column' ? 'select unavailable_inventory_column from jobs' : 'select id from jobs');

        return TalktoIncomingCommandResult::succeeded(['changed' => true]);
    }
}
