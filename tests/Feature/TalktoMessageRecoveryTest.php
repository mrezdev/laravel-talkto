<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\ResultCallbackReceiverContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoAttempt;
use Mrezdev\LaravelTalkto\Models\TalktoDeadLetter;
use Mrezdev\LaravelTalkto\Models\TalktoEvent;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoDeadLetterQueue;
use Mrezdev\LaravelTalkto\Services\TalktoDispatchClaimingService;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResolver;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;
use Mrezdev\LaravelTalkto\Services\TalktoMessageRecoveryService;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory;
use Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher;
use Mrezdev\LaravelTalkto\Services\TalktoPruningService;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackMessageFactory;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchTestHooks;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;

beforeEach(function (): void {
    config([
        'queue.default' => 'sync',
        'talkto.retry.max_attempts' => 1,
        'talkto.outgoing.peer' => ['url' => 'https://peer.invalid', 'secret' => 'synthetic-recovery-fixture-secret'],
    ]);

    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    expect($this->artisan('migrate')->run())->toBe(0);
});

afterEach(function (): void {
    TalktoDispatchTestHooks::reset();
    DB::purge('recovery_source');
});

test('recovery without a trusted host authority leaves the ordinary installation untouched', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $request = recoveryRequest($message);
    $before = recoveryStoredRows();

    expect(app(TalktoMessageRecoveryService::class)->inspect($request))->toMatchArray(['eligible' => false, 'reason' => 'authorization_required'])
        ->and(app(TalktoMessageRecoveryService::class)->recover($request))->toMatchArray(['eligible' => false, 'reason' => 'authorization_required'])
        ->and(recoveryStoredRows())->toBe($before)
        ->and(Schema::hasTable('talkto_dispatch_intents'))->toBeFalse();
    Http::assertSentCount(1);
});

test('inspection is read only and controlled delivery appends a normal transport attempt to the same message', function (): void {
    config(['talkto.dead_letter.enabled' => false]);
    Http::fake(['*' => Http::sequence()
        ->pushStatus(503)
        ->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $request = recoveryRequest($message);
    $before = recoveryStoredRows();
    $identity = recoveryMessageIdentity($message);
    $originalAttempt = $message->attempts()->sole()->getRawOriginal();
    $service = app(TalktoMessageRecoveryService::class);

    expect($service->inspect($request))->toMatchArray(['eligible' => true, 'category' => 'outgoing_transport'])
        ->and(recoveryStoredRows())->toBe($before)
        ->and($authority->row($message)->new_status)->toBe('unused');
    Http::assertSentCount(1);

    $sawCommittedClaim = false;
    TalktoDispatchTestHooks::set('dispatch.before_queue', function (array $context) use ($message, $authority, &$sawCommittedClaim): void {
        if (($context['operation'] ?? null) !== 'controlled-recovery') {
            return;
        }

        $sawCommittedClaim = $message->getConnection()->transactionLevel() === 0
            && $authority->row($message)->new_status === 'consumed'
            && $message->events()->where('event_type', 'message_recovery_claimed')->exists();
        recoveryRunSendJob($message);
    });

    expect($service->recover($request))->toMatchArray(['status' => 'completed', 'category' => 'outgoing_transport'])
        ->and($sawCommittedClaim)->toBeTrue();

    $message->refresh();
    $attempts = $message->attempts()->orderBy('attempt_no')->get();
    expect(recoveryMessageIdentity($message))->toBe($identity)
        ->and($message->overall_status)->toBe('destination_received')
        ->and($message->attempts)->toBe(2)
        ->and($message->retry_count)->toBe(0)
        ->and($message->max_attempts)->toBe(1)
        ->and($attempts->first()->getRawOriginal())->toBe($originalAttempt)
        ->and($attempts->pluck('status')->all())->toBe(['failed_final', 'sent'])
        ->and(TalktoMessage::query()->count())->toBe(1)
        ->and(TalktoDeadLetter::query()->count())->toBe(0)
        ->and($message->events()->where('event_type', 'message_recovery_completed')->count())->toBe(1);
    expect($message->events()->where('event_type', 'message_recovery_authorized')->sole()->meta)->toMatchArray([
        'request_id' => $request->requestId,
        'operator_id' => 'recovery-operator',
        'operator_type' => 'service',
        'reason' => 'peer_delivery_reconciled',
    ]);
    Http::assertSentCount(2);
    $envelopes = Http::recorded()->map(fn (array $delivery): array => $delivery[0]->data())->all();
    expect($envelopes[1])->toBe($envelopes[0]);

    expect($service->recover($request))->toMatchArray([
        'reason' => 'recovery_allowance_consumed',
        'allowance' => ['exists' => true, 'consumed' => true, 'duplicate_request' => true],
    ])->and($service->recover(recoveryRequest($message)))->toMatchArray([
        'reason' => 'recovery_allowance_consumed',
        'allowance' => ['exists' => true, 'consumed' => true, 'duplicate_request' => false],
    ]);
    Http::assertSentCount(2);
});

test('controlled callback recovery delivers the existing result through the receiver without rerunning the handler', function (): void {
    config([
        'talkto.callbacks.enabled' => true,
        'talkto.callbacks.auto_dispatch' => true,
        'talkto.incoming.testing' => ['secret' => 'synthetic-recovery-fixture-secret', 'allowed_commands' => ['talkto.result' => ['driver' => 'none']]],
        'talkto.outgoing.testing' => ['url' => 'https://testing.invalid', 'secret' => 'synthetic-recovery-fixture-secret'],
        'database.connections.recovery_source' => config('database.connections.sqlite'),
    ]);

    config(['talkto.database.connection' => 'recovery_source', 'talkto.service' => 'peer']);
    try {
        foreach (glob(__DIR__.'/../../database/migrations/*.php') as $migration) {
            (require $migration)->up();
        }
        $source = app(TalktoOutgoingMessageFactory::class)->create('testing', 'inventory.confirm', ['sample' => true], [
            'message_id' => 'callback-recovery-original',
            'overall_status' => 'destination_received',
            'transport_status' => 'sent',
            'destination_receive_status' => 'received',
            'destination_action_status' => 'queued',
        ]);
    } finally {
        config(['talkto.database.connection' => null, 'talkto.service' => 'testing']);
    }

    $receiveResult = function (array $envelope, array $headers): array {
        config(['talkto.database.connection' => 'recovery_source', 'talkto.service' => 'peer']);
        try {
            return app(ResultCallbackReceiverContract::class)->receiveResult($envelope, $headers);
        } finally {
            config(['talkto.database.connection' => null, 'talkto.service' => 'testing']);
        }
    };

    $incoming = recoveryIncomingMessage($source->message_id, $source->correlation_id);
    $builder = app(TalktoResultCallbackEnvelopeBuilder::class);
    $failure = $builder->buildEnvelope($incoming, TalktoIncomingCommandResult::failedFinal('Fixture earlier failure.'));
    expect($receiveResult($failure, $builder->buildHeaders($failure)))->toMatchArray(['accepted' => true, 'status' => 'applied'])
        ->and(DB::connection('recovery_source')->table('talkto_messages')->where('message_id', $source->message_id)->value('overall_status'))->toBe('failed_final');

    $callbackDeliveries = 0;
    Http::fake(function (Request $request) use (&$callbackDeliveries, $receiveResult) {
        return ++$callbackDeliveries === 1
            ? Http::response('Unavailable.', 503)
            : Http::response($receiveResult($request->data(), $request->headers()));
    });

    $handler = Mockery::mock(TalktoIncomingCommandHandler::class);
    $handler->shouldReceive('handle')->once()->andReturn(TalktoIncomingCommandResult::succeeded(['applied' => true]));
    $resolver = Mockery::mock(TalktoIncomingCommandResolver::class);
    $resolver->shouldReceive('resolve')->once()->andReturn($handler);
    (new ProcessIncomingTalktoMessage($incoming->id))->handle($resolver);

    $callback = TalktoMessage::query()->where('direction', 'outgoing')->sole();
    $incomingBefore = $incoming->refresh()->getRawOriginal();
    $handlerAttempt = $incoming->attempts()->sole()->getRawOriginal();
    $callbackBefore = recoveryMessageIdentity($callback);
    recoveryHostAuthority($callback);

    $service = app(TalktoMessageRecoveryService::class);
    $request = recoveryRequest($callback);
    expect($callback->overall_status)->toBe('failed_final')
        ->and($service->inspect($request))->toMatchArray(['eligible' => true, 'category' => 'callback_delivery'])
        ->and($service->recover($request))->toMatchArray(['status' => 'completed', 'category' => 'callback_delivery'])
        ->and($callbackDeliveries)->toBe(2)
        ->and($callback->refresh()->overall_status)->toBe('completed')
        ->and(recoveryMessageIdentity($callback))->toBe($callbackBefore)
        ->and($incoming->refresh()->getRawOriginal())->toBe($incomingBefore)
        ->and($incoming->attempts()->sole()->getRawOriginal())->toBe($handlerAttempt)
        ->and(TalktoMessage::query()->where('direction', 'outgoing')->count())->toBe(1)
        ->and(DB::connection('recovery_source')->table('talkto_messages')->where('message_id', $source->message_id)->value('overall_status'))->toBe('completed')
        ->and(DB::connection('recovery_source')->table('talkto_events')->where('event_type', 'result_callback_applied')->count())->toBe(2)
        ->and($receiveResult($failure, $builder->buildHeaders($failure)))->toMatchArray(['accepted' => true, 'status' => 'stale_ignored'])
        ->and(DB::connection('recovery_source')->table('talkto_messages')->where('message_id', $source->message_id)->value('overall_status'))->toBe('completed');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://peer.invalid/api/talkto/callback'
        && $request['parent_message_id'] === $source->message_id && $request->hasHeader('X-Talkto-Signature'));
});

test('controlled inspection and execution return the same denial for an unchanged record', function (array $changes, string $reason): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $message->forceFill($changes)->save();
    config(['talkto.storage.enforce_current_service' => false]);
    recoveryHostAuthority($message);
    $request = recoveryRequest($message);
    $service = app(TalktoMessageRecoveryService::class);
    $before = recoveryStoredRows();

    expect($service->inspect($request))->toMatchArray(['eligible' => false, 'reason' => $reason])
        ->and($service->recover($request))->toMatchArray(['eligible' => false, 'reason' => $reason])
        ->and(recoveryStoredRows())->toBe($before);
    Http::assertSentCount(1);
})->with([
    'wrong service despite legacy override' => [['source_service' => 'another-service'], 'wrong_service'],
    'unsupported terminal state' => [['overall_status' => 'cancelled'], 'unsupported_status'],
    'successful state' => [['overall_status' => 'completed'], 'terminal_success'],
    'successful component' => [['destination_action_status' => 'succeeded'], 'terminal_success'],
    'active operation' => [['locked_by' => 'sender:fixture:1'], 'active_processing'],
    'active claim' => [['locked_by' => 'dispatch-claim:retry:fixture'], 'active_dispatch_claim'],
    'reliable investigation' => [['locked_by' => 'reliable-callback:fixture'], 'reliable_callback_investigation_required'],
]);

test('recovery denies missing enrollment, unsupported routing and absent safety evidence', function (string $scenario, string $reason): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($scenario === 'missing enrollment' ? null : $message);

    match ($scenario) {
        'denied authority' => $authority->authorized = false,
        'unknown delivery' => $authority->safeDelivery = false,
        'old worker' => $authority->workersStopped = false,
        'custom job' => config(['talkto.jobs.send_message' => RecoveryCustomSendJob::class]),
        'async routing' => config(['queue.default' => 'redis', 'queue.connections.sync.driver' => 'null']),
        default => null,
    };

    $before = recoveryStoredRows();
    $request = recoveryRequest($message);
    $service = app(TalktoMessageRecoveryService::class);
    expect($service->inspect($request))->toMatchArray(['eligible' => false, 'reason' => $reason])
        ->and($service->recover($request))->toMatchArray(['eligible' => false, 'reason' => $reason])
        ->and(recoveryStoredRows())->toBe($before);
    Http::assertSentCount(1);
})->with([
    ['missing enrollment', 'recovery_allowance_missing'],
    ['denied authority', 'authorization_denied'],
    ['unknown delivery', 'business_outcome_uncertain'],
    ['old worker', 'unsafe_worker_ownership'],
    ['custom job', 'unsupported_runtime_configuration'],
    ['async routing', 'unsupported_runtime_configuration'],
]);

test('a transport exception without a persisted HTTP outcome requires investigation', function (): void {
    $httpCalls = 0;
    Http::fake(function () use (&$httpCalls): never {
        $httpCalls++;
        throw new ConnectionException('Synthetic missing transport outcome.');
    });
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $service = app(TalktoMessageRecoveryService::class);
    $request = recoveryRequest($message);

    expect($message->overall_status)->toBe('failed_final')
        ->and($service->inspect($request))->toMatchArray(['eligible' => false, 'reason' => 'recovery_evidence_missing'])
        ->and($service->recover($request))->toMatchArray(['eligible' => false, 'reason' => 'recovery_evidence_missing'])
        ->and($authority->row($message)->new_status)->toBe('unused')
        ->and($httpCalls)->toBe(1);
});

test('worker configuration drift cannot deliver a callback through the command endpoint', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $incoming = recoveryIncomingMessage('callback-routing-drift', 'routing-drift-correlation');
    $incoming->forceFill(['overall_status' => 'succeeded', 'destination_action_status' => 'succeeded'])->save();
    $callback = app(TalktoResultCallbackMessageFactory::class)->createForIncomingResult($incoming, TalktoIncomingCommandResult::succeeded());
    recoveryRunSendJob($callback);
    $callback->refresh();
    $authority = recoveryHostAuthority($callback);
    Queue::before(fn (JobProcessing $event) => config(['talkto.callbacks.command' => 'replacement.result']));

    $request = recoveryRequest($callback);
    $service = app(TalktoMessageRecoveryService::class);
    expect($service->inspect($request))->toMatchArray(['eligible' => true, 'category' => 'callback_delivery'])
        ->and($service->recover($request))->toMatchArray(['status' => 'investigation_required'])
        ->and($callback->refresh()->attempts)->toBe(1)
        ->and($callback->overall_status)->toBe('failed_final')
        ->and($authority->row($callback)->new_status)->toBe('consumed');
    Http::assertSentCount(1);
});

test('a legacy incoming runtime remains inspect only even with an unused allowance', function (): void {
    config(['talkto.callbacks.enabled' => false]);
    Http::fake();
    $incoming = recoveryIncomingMessage('terminal-incoming');
    $handler = Mockery::mock(TalktoIncomingCommandHandler::class);
    $handler->shouldReceive('handle')->once()->andReturn(TalktoIncomingCommandResult::failedFinal('Fixture failure.'));
    $resolver = Mockery::mock(TalktoIncomingCommandResolver::class);
    $resolver->shouldReceive('resolve')->once()->andReturn($handler);
    app()->instance(TalktoIncomingCommandResolver::class, $resolver);
    (new ProcessIncomingTalktoMessage($incoming->id))->handle();

    $incoming->refresh();
    $authority = recoveryHostAuthority($incoming);
    $service = app(TalktoMessageRecoveryService::class);
    $request = recoveryRequest($incoming, 'incoming');
    expect($incoming->overall_status)->toBe('failed_final')
        ->and($service->inspect($request))->toMatchArray(['eligible' => false, 'category' => 'incoming_handler'])
        ->and($service->recover($request))->toMatchArray(['eligible' => false, 'category' => 'incoming_handler'])
        ->and($authority->row($incoming)->new_status)->toBe('unused')
        ->and($incoming->attempts()->count())->toBe(1);
    Http::assertNothingSent();
});

test('destination failure and pre-persistence validation do not create a source resend or replacement incoming message', function (): void {
    Http::fake();
    recoveryHostAuthority();
    $source = recoveryOutgoingMessage('destination-handler-failed', [
        'overall_status' => 'failed_final',
        'transport_status' => 'sent',
        'destination_receive_status' => 'received',
        'destination_action_status' => 'failed_final',
    ]);
    $service = app(TalktoMessageRecoveryService::class);

    expect($service->recover(recoveryRequest($source)))->toMatchArray(['category' => 'destination_failure', 'eligible' => false])
        ->and($service->recover(recoveryRequest('invalid-incoming-envelope', 'incoming')))->toMatchArray(['reason' => 'message_not_found', 'eligible' => false])
        ->and(TalktoMessage::query()->sole()->id)->toBe($source->id)
        ->and(TalktoAttempt::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('inspection does not reveal message details to an untrusted actor', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    recoveryHostAuthority($message);
    $service = app(TalktoMessageRecoveryService::class);
    $unknown = recoveryRequest($message, operator: 'untrusted-principal');

    $reading = $service->inspect($unknown);
    expect($reading['eligible'])->toBeFalse()
        ->and($reading['reason'])->toBe('authorization_denied')
        ->and(json_encode($reading, JSON_THROW_ON_ERROR))->not->toContain($message->message_id, $message->overall_status, 'inventory.confirm');
    Http::assertSentCount(1);
});

test('a request for the other direction cannot consume the allowance', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);

    expect(app(TalktoMessageRecoveryService::class)->recover(recoveryRequest($message, 'incoming')))->toMatchArray(['eligible' => false])
        ->and($authority->row($message)->new_status)->toBe('unused');
    Http::assertSentCount(1);
});

test('authorization is revalidated on the same connection inside the claim transaction', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $authority->rejectInTransaction = true;
    $before = recoveryStoredRows();
    $request = recoveryRequest($message);
    $service = app(TalktoMessageRecoveryService::class);

    expect($service->inspect($request))->toMatchArray(['eligible' => true])
        ->and($service->recover($request))->toMatchArray(['eligible' => false, 'reason' => 'authorization_denied'])
        ->and(recoveryStoredRows())->toBe($before);
    Http::assertSentCount(1);
});

test('the allowance, message claim and required audit records roll back together', function (string $failingWrite): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $before = recoveryStoredRows();

    if ($failingWrite === 'allowance') {
        $authority->failOnConsume = true;
    } elseif ($failingWrite === 'message') {
        TalktoMessage::saving(fn (TalktoMessage $current): ?bool => $current->isDirty('locked_by') ? false : null);
    } else {
        TalktoEvent::creating(fn (TalktoEvent $event): ?bool => $event->event_type === 'message_recovery_claimed' ? false : null);
    }

    $result = app(TalktoMessageRecoveryService::class)->recover(recoveryRequest($message));
    expect($result['status'])->not->toBe('completed')
        ->and(recoveryStoredRows())->toBe($before)
        ->and($authority->row($message)->new_status)->toBe('unused');
    Http::assertSentCount(1);
})->with(['allowance', 'message', 'event']);

test('a different connection or outer transaction cannot partially consume an allowance', function (bool $outerTransaction): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $before = recoveryStoredRows();
    $service = app(TalktoMessageRecoveryService::class);
    $request = recoveryRequest($message);

    if ($outerTransaction) {
        $result = $message->getConnection()->transaction(fn (): array => $service->recover($request));
    } else {
        config(['database.connections.recovery_source' => config('database.connections.sqlite')]);
        app()->instance(TalktoRecoveryAuthority::class, new RecoveryAuthorityFixture(DB::connection('recovery_source')));
        $result = $service->recover($request);
    }

    expect($result['eligible'])->toBeFalse()
        ->and(recoveryStoredRows())->toBe($before)
        ->and($authority->row($message)->new_status)->toBe('unused');
    Http::assertSentCount(1);
})->with([true, false]);

test('a confirmed pre-push failure restores an owned message without refunding recovery', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $request = recoveryRequest($message);
    $service = app(TalktoMessageRecoveryService::class);
    $priorState = $message->only(['overall_status', 'transport_status', 'locked_at', 'locked_by', 'attempts', 'retry_count', 'last_error']);
    TalktoDispatchTestHooks::set('dispatch.before_queue', fn () => throw new RuntimeException('Synthetic failure before the queue call.'));

    expect($service->recover($request))->toMatchArray(['status' => 'dispatch_failed'])
        ->and($message->refresh()->only(array_keys($priorState)))->toBe($priorState)
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($service->recover($request))->toMatchArray(['reason' => 'recovery_allowance_consumed'])
        ->and($message->attempts()->count())->toBe(1);
    Http::assertSentCount(1);
});

test('late compensation leaves a newer terminal result and consumed allowance intact', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    TalktoDispatchTestHooks::set('dispatch.before_queue', function () use ($message): void {
        $message->fresh()->forceFill([
            'overall_status' => 'completed',
            'transport_status' => 'sent',
            'destination_action_status' => 'succeeded',
            'locked_at' => null,
            'locked_by' => null,
        ])->save();

        throw new RuntimeException('Synthetic failure after the competing result.');
    });

    app(TalktoMessageRecoveryService::class)->recover(recoveryRequest($message));
    expect($message->refresh()->overall_status)->toBe('completed')
        ->and($message->destination_action_status)->toBe('succeeded')
        ->and($authority->row($message)->new_status)->toBe('consumed');
    Http::assertSentCount(1);
});

test('a queue exception after the actual worker response does not roll back or refund recovery', function (): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    Queue::after(fn (JobProcessed $event) => throw new RuntimeException('Synthetic queue acknowledgement failure.'));

    $service = app(TalktoMessageRecoveryService::class);
    $request = recoveryRequest($message);
    expect($service->recover($request)['status'])->toBeIn(['completed', 'investigation_required'])
        ->and($message->refresh()->overall_status)->toBe('destination_received')
        ->and($message->attempts()->count())->toBe(2)
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($service->recover($request))->toMatchArray(['reason' => 'recovery_allowance_consumed']);
    Http::assertSentCount(2);
});

test('recovery does not publish again when transport succeeded but its local result could not be persisted', function (): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    TalktoMessage::saving(function (TalktoMessage $current): void {
        if ($current->isDirty('overall_status') && $current->overall_status === 'destination_received') {
            throw new RuntimeException('Synthetic transport result persistence failure.');
        }
    });

    $service = app(TalktoMessageRecoveryService::class);
    $request = recoveryRequest($message);
    expect($service->recover($request))->toMatchArray(['status' => 'investigation_required'])
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($message->refresh()->overall_status)->toBe('sending')
        ->and($message->attempts()->count())->toBe(2)
        ->and(app(TalktoDispatchClaimingService::class)->claimStaleRecovery($message, 0, 'stale-recovery')->claimed)->toBeFalse()
        ->and($service->recover($request))->toMatchArray(['reason' => 'recovery_allowance_consumed']);
    Http::assertSentCount(2);
});

test('legacy retry, forced dead-letter and stale claims cannot take an active controlled claim', function (): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = recoveryFailedTransport();
    $deadLetter = TalktoDeadLetter::query()->sole();
    recoveryHostAuthority($message);
    config(['talkto.retry.retryable_statuses' => ['failed_final', 'waiting_to_send', 'pending']]);
    $competingClaims = [];
    TalktoDispatchTestHooks::set('dispatch.before_queue', function () use ($message, $deadLetter, &$competingClaims): void {
        $this->travel(20)->minutes();
        $claims = app(TalktoDispatchClaimingService::class);
        $competingClaims = [
            $claims->claimRetry($message, 'panel-retry', true)->claimed,
            $claims->claimDeadLetterForReprocess($deadLetter, true, 'dlq-reprocess')->claimed,
            $claims->claimStaleRecovery($message, 10, 'stale-recovery')->claimed,
        ];
    });

    expect(app(TalktoMessageRecoveryService::class)->recover(recoveryRequest($message)))->toMatchArray(['status' => 'completed'])
        ->and($competingClaims)->toBe([false, false, false])
        ->and($message->attempts()->count())->toBe(2);
    Http::assertSentCount(2);
});

test('pruning package evidence cannot reopen a consumed allowance', function (string $type): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $request = recoveryRequest($message);
    $service = app(TalktoMessageRecoveryService::class);
    TalktoDispatchTestHooks::set('dispatch.before_queue', fn () => throw new RuntimeException('Synthetic rejection before publication.'));
    expect($service->recover($request))->toMatchArray(['status' => 'dispatch_failed'])
        ->and($authority->row($message)->new_status)->toBe('consumed');

    $this->travel(2)->days();
    expect(app(TalktoPruningService::class)->prune($type, 3600, 100, false)['totals']['deleted'])->toBeGreaterThan(0);
    if ($type === 'dead-letters') {
        expect(TalktoDeadLetter::query()->count())->toBe(0);
        app(TalktoDeadLetterQueue::class)->store($message->refresh(), 'Retained fixture failure.');
    }
    if ($message->fresh() === null) {
        $replacement = recoveryOutgoingMessage($message->message_id);
        expect($replacement->id)->not->toBe($message->id);
    }

    expect($authority->row($message)->new_status)->toBe('consumed')
        ->and($service->recover(recoveryRequest($message))['eligible'])->toBeFalse();
    Http::assertSentCount(1);
})->with(['attempts', 'events', 'dead-letters', 'messages', 'all']);

test('missing host allowance evidence is never treated as an unused allowance', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    recoveryHostAuthority($message);
    $request = recoveryRequest($message);
    $service = app(TalktoMessageRecoveryService::class);
    TalktoDispatchTestHooks::set('dispatch.before_queue', fn () => throw new RuntimeException('Synthetic rejection before publication.'));
    expect($service->recover($request))->toMatchArray(['status' => 'dispatch_failed']);

    DB::table(RecoveryAuthorityFixture::TABLE)->delete();
    expect($service->recover(recoveryRequest($message)))->toMatchArray(['eligible' => false, 'reason' => 'recovery_allowance_missing']);
    Http::assertSentCount(1);
});

test('custom recovery reasons require a durable reference bound to the actor and request', function (): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $service = app(TalktoMessageRecoveryService::class);
    $reason = 'Reconciled with the peer. Authorization: Bearer synthetic-private-value';
    $request = new TalktoRecoveryRequest($message->message_id, 'outgoing', $authority->operatorId, $authority->operatorType, $reason, (string) Str::uuid());

    expect($service->inspect($request))->toMatchArray(['eligible' => false, 'reason' => 'audit_reason_unavailable'])
        ->and($service->recover($request))->toMatchArray(['eligible' => false, 'reason' => 'audit_reason_unavailable'])
        ->and($authority->row($message)->new_status)->toBe('unused');

    $reference = $authority->approveReason($message, $request);
    $substituted = new TalktoRecoveryRequest($message->message_id, 'outgoing', $authority->operatorId, $authority->operatorType, 'A substituted reason.', $request->requestId);
    expect($service->inspect($substituted))->toMatchArray(['eligible' => false, 'reason' => 'audit_reason_unavailable'])
        ->and($service->inspect($request))->toMatchArray(['eligible' => true])
        ->and($service->recover($request))->toMatchArray(['status' => 'completed']);

    $event = $message->events()->where('event_type', 'message_recovery_authorized')->sole();
    expect($event->meta)->toMatchArray([
        'reason_reference' => $reference,
        'request_id' => $request->requestId,
        'operator_id' => $authority->operatorId,
    ])->and($event->getRawOriginal('meta'))->not->toContain('synthetic-private-value')
        ->and(json_decode($authority->row($message)->meta, true, flags: JSON_THROW_ON_ERROR)['reason_approval']['reason'])->toBe($reason);
});

test('configured core tables and storage work alongside existing optional features', function (): void {
    config([
        'database.connections.recovery_source' => config('database.connections.sqlite'),
        'talkto.database.connection' => 'recovery_source',
        'talkto.database.tables.messages' => 'recovery_messages',
        'talkto.database.tables.attempts' => 'recovery_attempts',
        'talkto.database.tables.events' => 'recovery_events',
        'talkto.database.tables.dead_letters' => 'recovery_dead_letters',
        'talkto.dispatch_intents.enabled' => true,
        'talkto.callbacks.reliable.enabled' => true,
    ]);
    foreach (glob(__DIR__.'/../../database/migrations/*.php') as $migration) {
        (require $migration)->up();
    }
    (require __DIR__.'/../../database/dispatch-intents/2026_10_28_000001_create_talkto_dispatch_intents_table.php')->up();
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    $database = $message->getConnection();

    expect(app(TalktoMessageRecoveryService::class)->recover(recoveryRequest($message)))->toMatchArray(['status' => 'completed'])
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($database->table('recovery_messages')->sole()->overall_status)->toBe('destination_received')
        ->and($database->table('recovery_attempts')->count())->toBe(2)
        ->and($database->table('recovery_events')->where('event_type', 'message_recovery_completed')->count())->toBe(1)
        ->and($database->table('talkto_dispatch_intents')->count())->toBe(0)
        ->and(DB::connection('sqlite')->table('talkto_messages')->count())->toBe(0);
    Http::assertSentCount(2);
});

test('unsupported message model adapters fail before consuming an allowance', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryFailedTransport();
    $authority = recoveryHostAuthority($message);
    config(['talkto.models.message' => RecoveryCustomMessage::class]);

    expect(app(TalktoMessageRecoveryService::class)->recover(recoveryRequest($message)))->toMatchArray(['reason' => 'incompatible_storage'])
        ->and($authority->row($message)->new_status)->toBe('unused');
    Http::assertSentCount(1);
});

test('malformed recovery requests cannot represent an authorized operation', function (array $changes): void {
    $request = $changes + [
        'messageId' => 'original-message',
        'direction' => 'outgoing',
        'operatorId' => 'recovery-operator',
        'operatorType' => 'service',
        'reason' => 'Reviewed delivery.',
        'requestId' => (string) Str::uuid(),
    ];

    expect(fn () => new TalktoRecoveryRequest(...$request))->toThrow(InvalidArgumentException::class);
})->with([
    'missing message' => [['messageId' => '']],
    'unsupported direction' => [['direction' => 'either']],
    'operator contains personal contact' => [['operatorId' => 'person@example.invalid']],
    'unsupported operator type' => [['operatorType' => 'anonymous']],
    'missing reason' => [['reason' => ' ']],
    'oversize reason' => [['reason' => str_repeat('x', 201)]],
    'invalid request ID' => [['requestId' => 'reused-id']],
]);

function recoveryHostAuthority(?TalktoMessage $message = null): RecoveryAuthorityFixture
{
    $authority = RecoveryAuthorityFixture::install();
    if ($message !== null) {
        $authority->seed($message);
    }
    app()->instance(TalktoRecoveryAuthority::class, $authority);

    return $authority;
}

function recoveryRequest(TalktoMessage|string $message, string $direction = 'outgoing', string $operator = 'recovery-operator'): TalktoRecoveryRequest
{
    return new TalktoRecoveryRequest(
        $message instanceof TalktoMessage ? $message->message_id : $message,
        $direction,
        $operator,
        'service',
        'peer_delivery_reconciled',
        (string) Str::uuid(),
    );
}

function recoveryOutgoingMessage(string $id = 'controlled-outgoing', array $options = []): TalktoMessage
{
    return app(TalktoOutgoingMessageFactory::class)->create('peer', 'inventory.confirm', ['sample' => true], $options + [
        'message_id' => $id,
        'correlation_id' => 'control-correlation-'.$id,
        'business_key' => 'business-'.$id,
        'idempotency_key' => 'idempotency-'.$id,
        'schema_version' => 2,
        'max_attempts' => 1,
    ]);
}

function recoveryFailedTransport(): TalktoMessage
{
    $message = recoveryOutgoingMessage();
    recoveryRunSendJob($message);

    return $message->refresh();
}

function recoveryRunSendJob(TalktoMessage $message): void
{
    (new SendTalktoMessage($message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));
}

function recoveryIncomingMessage(string $id, ?string $correlationId = null): TalktoMessage
{
    $payload = ['sample' => true];

    return TalktoMessage::query()->create([
        'message_id' => $id,
        'correlation_id' => $correlationId,
        'direction' => 'incoming',
        'source_service' => 'peer',
        'target_service' => 'testing',
        'command' => 'inventory.confirm',
        'overall_status' => 'queued',
        'destination_receive_status' => 'received',
        'destination_action_status' => 'queued',
        'payload' => $payload,
        'payload_hash' => app(TalktoPayloadHasher::class)->hash($payload),
        'max_attempts' => 1,
    ]);
}

function recoveryMessageIdentity(TalktoMessage $message): array
{
    return $message->only([
        'id', 'message_id', 'direction', 'source_service', 'target_service', 'command', 'correlation_id',
        'parent_message_id', 'business_key', 'idempotency_key', 'idempotency_fingerprint', 'payload', 'payload_hash', 'schema_version',
    ]);
}

function recoveryStoredRows(): array
{
    $tables = ['talkto_messages', 'talkto_events', 'talkto_attempts', 'talkto_dead_letters', RecoveryAuthorityFixture::TABLE];

    return collect($tables)->filter(fn (string $table): bool => Schema::hasTable($table))
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

class RecoveryCustomSendJob extends SendTalktoMessage {}

class RecoveryCustomMessage extends TalktoMessage {}
