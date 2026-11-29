<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\IncomingCommandResultContract;
use Mrezdev\LaravelTalkto\Contracts\ResultCallbackReceiverContract;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoDeadLetter;
use Mrezdev\LaravelTalkto\Models\TalktoEvent;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoDispatchClaimingService;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;
use Mrezdev\LaravelTalkto\Services\TalktoMessageRecoveryService;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory;
use Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher;
use Mrezdev\LaravelTalkto\Services\TalktoPruningService;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchTestHooks;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;

beforeEach(function (): void {
    config([
        'queue.default' => 'sync',
        'talkto.retry.max_attempts' => 1,
        'talkto.outgoing.peer' => ['url' => 'https://peer.invalid', 'secret' => 'synthetic-control-fixture-key'],
        'talkto.outgoing.testing' => ['url' => 'https://testing.invalid', 'secret' => 'synthetic-control-fixture-key'],
        'talkto.incoming.peer' => [
            'secret' => 'synthetic-control-fixture-key',
            'allowed_commands' => ['talkto.result' => ['driver' => 'none']],
        ],
    ]);

    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    expect($this->artisan('migrate')->run())->toBe(0);
});

afterEach(fn () => TalktoDispatchTestHooks::reset());

test('a signed success during controlled sending keeps the business result and records the real transport outcome', function (?int $httpStatus): void {
    [$message, $authority, $request] = controlledDeliveryFixture();
    $history = $message->attempts()->sole()->getRawOriginal();
    $succeeded = TalktoIncomingCommandResult::succeeded(['applied' => true]);
    $deliveries = 0;
    Http::fake(function () use ($message, $succeeded, $httpStatus, &$deliveries) {
        $deliveries++;
        expect(controlledDeliveryCallback($message, $succeeded)['status'])->toBe('applied')
            ->and(controlledDeliveryCallback($message, $succeeded)['status'])->toBe('duplicate')
            ->and(controlledDeliveryCallback($message, TalktoIncomingCommandResult::failedFinal('A delayed synthetic failure.'))['status'])->toBe('stale_ignored')
            ->and($message->fresh()->locked_by)->toStartWith('dispatch-claim:controlled-recovery:');

        if ($httpStatus === null) {
            throw new ConnectionException('Timeout after the peer accepted the controlled message.');
        }

        return Http::response(['received' => true, 'status' => 'queued'], $httpStatus);
    });

    $recovery = app(TalktoMessageRecoveryService::class);
    expect($recovery->recover($request))->toMatchArray(['status' => 'completed', 'reason' => 'destination_result_confirmed'])
        ->and($deliveries)->toBe(1)
        ->and($authority->row($message)->new_status)->toBe('consumed');

    $message->refresh();
    $attempts = $message->attempts()->orderBy('attempt_no')->get();
    $transportSucceeded = $httpStatus === 202;
    expect($message->overall_status)->toBe('completed')
        ->and($message->destination_action_status)->toBe('succeeded')
        ->and($message->transport_status)->toBe($transportSucceeded ? 'sent' : 'received')
        ->and($message->last_http_status)->toBe($httpStatus)
        ->and($message->locked_at)->toBeNull()
        ->and($message->locked_by)->toBeNull()
        ->and($attempts)->toHaveCount(2)
        ->and($attempts->first()->getRawOriginal())->toBe($history)
        ->and($attempts->last()->status)->toBe($transportSucceeded ? 'sent' : 'failed')
        ->and($attempts->last()->http_status)->toBe($httpStatus)
        ->and($message->events()->where('event_type', 'message_recovery_callback_confirmed')->sole()->meta)
        ->toMatchArray(['outcome' => 'destination_result_confirmed', 'transport_response_received' => $httpStatus !== null])
        ->and($message->events()->where('event_type', 'result_callback_applied')->sole()->meta['result'])->toBe(['applied' => true])
        ->and($recovery->recover($request)['reason'])->toBe('recovery_allowance_consumed');
})->with(['HTTP accepted' => [202], 'HTTP failed' => [503], 'connection failed' => [null]]);

test('a signed result before admission settles the claim without inventing a transport attempt', function (): void {
    [$message, $authority, $request] = controlledDeliveryFixture();
    $previous = $message->attempts()->sole()->getRawOriginal();
    Http::fake(fn () => throw new LogicException('An already reconciled operation cannot send.'));
    TalktoDispatchTestHooks::set('dispatch.before_queue', function () use ($message): void {
        expect(controlledDeliveryCallback($message, TalktoIncomingCommandResult::succeeded())['status'])->toBe('applied');
    });

    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['status' => 'completed', 'reason' => 'destination_result_confirmed'])
        ->and($message->refresh()->overall_status)->toBe('completed')
        ->and($message->locked_by)->toBeNull()
        ->and($message->attempts()->sole()->getRawOriginal())->toBe($previous)
        ->and($message->events()->where('event_type', 'message_recovery_callback_confirmed')->sole()->meta)
        ->toMatchArray(['transport_response_received' => false])
        ->and($authority->row($message)->new_status)->toBe('consumed');
    Http::assertNothingSent();
});

test('an early result with the wrong identity cannot reconcile a controlled claim', function (): void {
    [$message, , $request] = controlledDeliveryFixture();
    Http::fake(function () use ($message) {
        expect(controlledDeliveryCallback($message, TalktoIncomingCommandResult::succeeded(), 'wrong-correlation'))
            ->toMatchArray(['accepted' => false, 'error' => 'callback_controlled_identity_mismatch']);

        return Http::response('Unavailable.', 503);
    });

    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['status' => 'investigation_required', 'reason' => 'delivery_outcome_unknown'])
        ->and($message->refresh()->overall_status)->toBe('failed_final')
        ->and($message->locked_by)->toStartWith('dispatch-claim:controlled-recovery:')
        ->and($message->events()->where('event_type', 'message_recovery_callback_confirmed')->exists())->toBeFalse();
});

test('an older controlled sender cannot settle a newer claim after an early signed result', function (bool $succeeded): void {
    [$message, , $request] = controlledDeliveryFixture();
    $newClaim = app(TalktoDispatchClaimingService::class)->newClaimId('controlled-recovery');
    $result = $succeeded ? TalktoIncomingCommandResult::succeeded() : TalktoIncomingCommandResult::failedFinal('The peer reported a failure.');
    Http::fake(function () use ($message, $newClaim, $result) {
        expect(controlledDeliveryCallback($message, $result)['status'])->toBe('applied');
        $message->fresh()->forceFill(['locked_by' => $newClaim])->save();

        return Http::response(['received' => true, 'status' => 'queued'], 202);
    });

    expect(app(TalktoMessageRecoveryService::class)->recover($request)['status'])->toBe('investigation_required')
        ->and($message->refresh()->overall_status)->toBe($succeeded ? 'completed' : 'failed_final')
        ->and($message->locked_by)->toBe($newClaim)
        ->and($message->attempts()->latest('attempt_no')->first()->status)->toBe('sending')
        ->and($message->events()->where('event_type', 'message_recovery_callback_confirmed')->exists())->toBeFalse();
})->with(['success' => [true], 'final failure' => [false]]);

test('an uncertain delivery stays protected until its authentic result arrives', function (?int $httpStatus): void {
    [$message, $authority, $request] = controlledDeliveryFixture();
    $deliveries = 0;
    Http::fake(function () use ($httpStatus, &$deliveries) {
        $deliveries++;
        if ($httpStatus === null) {
            throw new ConnectionException('Synthetic timeout after possible remote execution.');
        }

        return Http::response('Unavailable.', $httpStatus);
    });
    $recovery = app(TalktoMessageRecoveryService::class);
    $result = $recovery->recover($request);

    $message->refresh();
    $attempt = $message->attempts()->latest('attempt_no')->first();
    $claimId = $message->locked_by;
    expect($result)->toMatchArray(['status' => 'investigation_required', 'reason' => 'delivery_outcome_unknown'])
        ->and($claimId)->toStartWith('dispatch-claim:controlled-recovery:')
        ->and($message->overall_status)->toBe('failed_final')
        ->and($attempt->status)->toBe('failed_final')
        ->and($attempt->http_status)->toBe($httpStatus)
        ->and($attempt->meta)->toMatchArray(['recovery_delivery_indeterminate' => true])
        ->and($authority->row($message)->new_status)->toBe('consumed');

    config(['talkto.retry.retryable_statuses' => ['failed_final']]);
    $this->travel(3)->hours();
    $claims = app(TalktoDispatchClaimingService::class);
    $deadLetter = TalktoDeadLetter::query()->where('message_id', $message->message_id)->sole();
    expect($claims->claimRetry($message, 'panel-retry', true)->claimed)->toBeFalse()
        ->and($claims->claimDeadLetterForReprocess($deadLetter, true, 'dlq-reprocess')->claimed)->toBeFalse()
        ->and($claims->claimStaleRecovery($message, 10, 'stale-recovery')->claimed)->toBeFalse()
        ->and(app(TalktoPruningService::class)->prune('messages', 3600, 100, false)['totals']['deleted'])->toBe(0);
    (new SendTalktoMessage((int) $message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));
    expect($recovery->recover($request)['reason'])->toBe('recovery_allowance_consumed')
        ->and($message->fresh()->locked_by)->toBe($claimId)
        ->and($deliveries)->toBe(1);

    $succeeded = TalktoIncomingCommandResult::succeeded(['applied' => true]);
    expect(controlledDeliveryCallback($message, $succeeded)['status'])->toBe('applied')
        ->and(controlledDeliveryCallback($message, $succeeded)['status'])->toBe('duplicate')
        ->and($message->refresh()->overall_status)->toBe('completed')
        ->and($message->locked_by)->toBeNull()
        ->and($attempt->fresh()->status)->toBe('failed_final')
        ->and($attempt->fresh()->http_status)->toBe($httpStatus)
        ->and($attempt->fresh()->meta)->toHaveKey('recovery_callback_id')
        ->and($authority->row($message)->new_status)->toBe('consumed');
})->with(['HTTP failed' => [503], 'connection failed' => [null]]);

test('a later signed result keeps an already settled controlled transport attempt unchanged', function (): void {
    [$message, , $request] = controlledDeliveryFixture();
    Http::fake(['*' => Http::response(['received' => true, 'status' => 'queued'], 202)]);
    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['status' => 'completed', 'reason' => 'transport_completed']);
    $attempt = $message->attempts()->latest('attempt_no')->first();
    $previous = $attempt->getRawOriginal();

    expect(controlledDeliveryCallback($message, TalktoIncomingCommandResult::succeeded())['status'])->toBe('applied')
        ->and($message->refresh()->overall_status)->toBe('completed')
        ->and($message->locked_by)->toBeNull()
        ->and($attempt->fresh()->getRawOriginal())->toBe($previous);
});

test('a failed recovery confirmation write retains the marker without discarding the signed result', function (): void {
    [$message, $authority, $request] = controlledDeliveryFixture();
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    expect(app(TalktoMessageRecoveryService::class)->recover($request)['status'])->toBe('investigation_required');
    $claimId = $message->refresh()->locked_by;
    $attempt = $message->attempts()->latest('attempt_no')->first();
    $attemptBefore = $attempt->getRawOriginal();

    TalktoEvent::creating(fn (TalktoEvent $event) => $event->event_type !== 'message_recovery_callback_confirmed');

    expect(controlledDeliveryCallback($message, TalktoIncomingCommandResult::succeeded(['applied' => true]))['status'])->toBe('applied')
        ->and($message->refresh()->overall_status)->toBe('completed')
        ->and($message->destination_action_status)->toBe('succeeded')
        ->and($message->locked_by)->toBe($claimId)
        ->and($attempt->fresh()->getRawOriginal())->toBe($attemptBefore)
        ->and($message->events()->where('event_type', 'message_recovery_callback_confirmed')->exists())->toBeFalse()
        ->and($message->events()->where('event_type', 'result_callback_applied')->sole()->meta['result'])->toBe(['applied' => true])
        ->and($authority->row($message)->new_status)->toBe('consumed');
});

test('a signed terminal failure during controlled sending preserves the destination result and settles transport separately', function (?int $httpStatus): void {
    [$message, $authority, $request] = controlledDeliveryFixture();
    $history = $message->attempts()->sole()->getRawOriginal();
    $failure = TalktoIncomingCommandResult::failedFinal('The peer reported a failed operation.');
    $callbackId = null;

    Http::fake(function () use ($message, $failure, $httpStatus, &$callbackId) {
        $reported = controlledDeliveryCallback($message, $failure);
        $callbackId = $reported['message_id'];
        expect($reported['status'])->toBe('applied')
            ->and(controlledDeliveryCallback($message, $failure)['status'])->toBe('duplicate')
            ->and($message->fresh()->destination_action_status)->toBe('failed_final')
            ->and($message->fresh()->transport_status)->toBe('sending');

        if ($httpStatus === null) {
            throw new ConnectionException('Synthetic connection loss after possible peer execution.');
        }

        return Http::response('Actual transport response.', $httpStatus);
    });

    $recovery = app(TalktoMessageRecoveryService::class);
    $result = $recovery->recover($request);
    $message->refresh();
    $attempts = $message->attempts()->orderBy('attempt_no')->get();
    $attempt = $attempts->last();
    $transportAccepted = $httpStatus === 202;
    $claimId = $message->locked_by;

    expect($attempt->status)->toBe($transportAccepted ? 'sent' : 'failed_final')
        ->and($attempts)->toHaveCount(2)
        ->and($attempts->first()->getRawOriginal())->toBe($history)
        ->and($attempt->http_status)->toBe($httpStatus)
        ->and($attempt->response_excerpt)->toBe($httpStatus === null ? null : 'Actual transport response.')
        ->and($attempt->error_class)->toBe(match ($httpStatus) {
            202 => null,
            null => ConnectionException::class,
            default => 'http_error',
        })
        ->and($attempt->meta)->toMatchArray(['recovery_failure_callback_id' => $callbackId])
        ->and($message->transport_status)->toBe($transportAccepted ? 'sent' : 'failed_final')
        ->and($message->last_http_status)->toBe($httpStatus)
        ->and($message->overall_status)->toBe('failed_final')
        ->and($message->destination_action_status)->toBe('failed_final')
        ->and($message->last_error)->toBe('The peer reported a failed operation.')
        ->and($message->next_retry_at)->toBeNull()
        ->and($message->next_attempt_at)->toBeNull()
        ->and($message->retry_count)->toBe(0)
        ->and($claimId)->toStartWith('dispatch-claim:controlled-recovery:')
        ->and($result)->toMatchArray([
            'status' => 'investigation_required',
            'reason' => $transportAccepted ? 'destination_outcome_unknown' : 'delivery_outcome_unknown',
            'transport_outcome' => $transportAccepted ? 'transport_completed' : 'delivery_outcome_unknown',
            'destination_outcome' => 'destination_failure_reported',
            'destination_status' => 'failed_final',
            'callback_message_id' => $callbackId,
            'http_status' => $httpStatus,
            'transport_response_received' => $httpStatus !== null,
        ])
        ->and($message->events()->where('event_type', 'message_recovery_investigation_required')->sole()->meta)
        ->toMatchArray([
            'transport_outcome' => $transportAccepted ? 'transport_completed' : 'delivery_outcome_unknown',
            'destination_outcome' => 'destination_failure_reported',
            'callback_message_id' => $callbackId,
        ])
        ->and($authority->row($message)->new_status)->toBe('consumed');

    config(['talkto.retry.retryable_statuses' => ['failed_final']]);
    $this->travel(3)->hours();
    $claims = app(TalktoDispatchClaimingService::class);
    $deadLetter = TalktoDeadLetter::query()->where('message_id', $message->message_id)->sole();
    expect($claims->claimRetry($message, 'panel-retry', true)->claimed)->toBeFalse()
        ->and($claims->claimDeadLetterForReprocess($deadLetter, true, 'dlq-reprocess')->claimed)->toBeFalse()
        ->and($claims->claimStaleRecovery($message, 10, 'stale-recovery')->claimed)->toBeFalse()
        ->and(app(TalktoPruningService::class)->prune('messages', 3600, 100, false)['totals']['deleted'])->toBe(0)
        ->and($recovery->recover($request)['reason'])->toBe('recovery_allowance_consumed')
        ->and($message->fresh()->locked_by)->toBe($claimId);

    $settled = $attempt->getRawOriginal();
    expect(controlledDeliveryCallback($message, TalktoIncomingCommandResult::succeeded(['applied' => true]))['status'])->toBe('applied')
        ->and(controlledDeliveryCallback($message, $failure)['status'])->toBe('stale_ignored')
        ->and($message->refresh()->overall_status)->toBe('completed')
        ->and($message->destination_action_status)->toBe('succeeded')
        ->and($message->locked_by)->toBeNull()
        ->and($attempt->fresh()->getRawOriginal())->toBe($settled)
        ->and($authority->row($message)->new_status)->toBe('consumed');
})->with(['HTTP accepted' => [202], 'HTTP client error' => [422], 'HTTP server error' => [503], 'connection lost' => [null]]);

test('a signed failure arriving before job admission cannot start transport or clear the claim', function (): void {
    [$message, $authority, $request] = controlledDeliveryFixture();
    $history = $message->attempts()->sole()->getRawOriginal();
    Http::fake(fn () => throw new LogicException('The report arrived before the new attempt started.'));
    TalktoDispatchTestHooks::set('dispatch.before_queue', function () use ($message): void {
        expect(controlledDeliveryCallback($message, TalktoIncomingCommandResult::failedFinal('Failure from a previous attempt.'))['status'])->toBe('applied');
    });

    $result = app(TalktoMessageRecoveryService::class)->recover($request);
    expect($result)->toMatchArray(['status' => 'investigation_required', 'reason' => 'transport_outcome_unknown'])
        ->and($message->refresh()->locked_by)->toBe($result['claim_id'])
        ->and($message->destination_action_status)->toBe('failed_final')
        ->and($message->attempts()->sole()->getRawOriginal())->toBe($history)
        ->and($authority->row($message)->new_status)->toBe('consumed');
    Http::assertNothingSent();

    expect(controlledDeliveryCallback($message, TalktoIncomingCommandResult::succeeded())['status'])->toBe('applied')
        ->and($message->refresh()->overall_status)->toBe('completed')
        ->and($message->locked_by)->toBeNull()
        ->and($message->attempts()->sole()->getRawOriginal())->toBe($history);
});

test('a delayed failure report cannot override a success that arrived before the HTTP response', function (): void {
    [$message, , $request] = controlledDeliveryFixture();
    $failure = TalktoIncomingCommandResult::failedFinal('Failure from a previous attempt.');
    Http::fake(function () use ($message, $failure) {
        expect(controlledDeliveryCallback($message, $failure)['status'])->toBe('applied')
            ->and(controlledDeliveryCallback($message, TalktoIncomingCommandResult::succeeded(['applied' => true]))['status'])->toBe('applied')
            ->and(controlledDeliveryCallback($message, $failure)['status'])->toBe('stale_ignored');

        return Http::response('Actual transport response.', 503);
    });

    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['status' => 'completed', 'reason' => 'destination_result_confirmed', 'http_status' => 503])
        ->and($message->refresh()->overall_status)->toBe('completed')
        ->and($message->locked_by)->toBeNull()
        ->and($message->attempts()->latest('attempt_no')->firstOrFail()->meta)
        ->toHaveKeys(['recovery_callback_id', 'recovery_failure_callback_id']);
});

test('a callback arriving after controlled transport is complete keeps the original transport evidence', function (string $status): void {
    [$message, , $request] = controlledDeliveryFixture();
    Http::fake(['*' => Http::response(['received' => true, 'status' => 'queued'], 202)]);
    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['status' => 'completed', 'reason' => 'transport_completed']);
    $attempt = $message->attempts()->latest('attempt_no')->firstOrFail();
    $history = $attempt->getRawOriginal();
    $callback = match ($status) {
        'failed_final' => TalktoIncomingCommandResult::failedFinal('Failure reported after transport completed.'),
        'failed_retryable' => TalktoIncomingCommandResult::failedRetryable('Retryable failure reported after transport completed.'),
        'skipped' => TalktoIncomingCommandResult::skipped('The destination skipped the request.'),
    };

    expect(controlledDeliveryCallback($message, $callback)['status'])->toBe('applied')
        ->and($message->refresh()->overall_status)->toBe($status === 'skipped' ? 'completed' : $status)
        ->and($message->destination_action_status)->toBe($status)
        ->and($message->locked_by)->toBeNull()
        ->and($attempt->fresh()->getRawOriginal())->toBe($history);
})->with(['failed_final', 'failed_retryable', 'skipped']);

test('an invalid terminal failure callback cannot supply controlled settlement evidence', function (array $envelopeEdits, array $resultEdits, string $error): void {
    [$message, , $request] = controlledDeliveryFixture();
    config([
        'talkto.incoming.other-peer' => config('talkto.incoming.peer'),
        'talkto.outgoing.other-peer' => config('talkto.outgoing.peer'),
    ]);
    Http::fake(function () use ($message, $envelopeEdits, $resultEdits, $error) {
        $callback = TalktoIncomingCommandResult::failedFinal('Unrelated or contradictory failure report.');
        expect(controlledDeliveryCallback($message, $callback, envelopeEdits: $envelopeEdits, resultEdits: $resultEdits))
            ->toMatchArray(['accepted' => false, 'error' => $error]);

        return Http::response(['received' => true, 'status' => 'queued'], 202);
    });

    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['status' => 'completed', 'reason' => 'transport_completed'])
        ->and($message->refresh()->overall_status)->toBe('destination_received')
        ->and($message->locked_by)->toBeNull()
        ->and($message->attempts()->latest('attempt_no')->firstOrFail()->meta)
        ->not->toHaveKey('recovery_failure_callback_id');
})->with([
    'wrong source' => [['source' => 'other-peer'], [], 'callback_relationship_mismatch'],
    'wrong destination' => [['target' => 'other-peer'], [], 'wrong_target'],
    'wrong original command' => [[], ['original_command' => 'inventory.other'], 'callback_original_command_mismatch'],
    'wrong correlation' => [['correlation_id' => 'other-correlation'], [], 'callback_controlled_identity_mismatch'],
    'wrong parent' => [['parent_message_id' => 'other-parent'], [], 'callback_parent_message_mismatch'],
    'conflicting success flag' => [[], ['succeeded' => true], 'callback_controlled_identity_mismatch'],
    'conflicting retry flag' => [[], ['retryable' => true], 'callback_controlled_identity_mismatch'],
    'conflicting skipped flag' => [[], ['skipped' => true], 'callback_controlled_identity_mismatch'],
]);

test('a terminal failure without signature verification cannot supply controlled settlement evidence', function (): void {
    [$message, , $request] = controlledDeliveryFixture();
    $callback = null;
    Http::fake(function () use ($message, &$callback) {
        config(['talkto.security.require_signature' => false, 'talkto.security.replay_protection.enabled' => false]);
        try {
            $callback = controlledDeliveryCallback($message, TalktoIncomingCommandResult::failedFinal('Unverified failure report.'), signed: false);
        } finally {
            config(['talkto.security.require_signature' => true, 'talkto.security.replay_protection.enabled' => true]);
        }

        return Http::response(['received' => true, 'status' => 'queued'], 202);
    });

    $result = app(TalktoMessageRecoveryService::class)->recover($request);
    expect($callback)->toMatchArray(['accepted' => false, 'error' => 'callback_controlled_identity_mismatch'])
        ->and($result)->toMatchArray(['status' => 'completed', 'reason' => 'transport_completed'])
        ->and($message->refresh()->overall_status)->toBe('destination_received')
        ->and($message->locked_by)->toBeNull();
});

test('an unsigned success cannot release the investigation claim after a reported failure', function (): void {
    [$message, $authority, $request] = controlledDeliveryFixture();
    Http::fake(function () use ($message) {
        controlledDeliveryCallback($message, TalktoIncomingCommandResult::failedFinal('Failure from a previous attempt.'));

        return Http::response('Actual transport response.', 202);
    });
    $result = app(TalktoMessageRecoveryService::class)->recover($request);
    expect($result)->toMatchArray(['status' => 'investigation_required', 'reason' => 'destination_outcome_unknown']);

    $succeeded = TalktoIncomingCommandResult::succeeded(['applied' => true]);
    config(['talkto.security.require_signature' => false, 'talkto.security.replay_protection.enabled' => false]);
    expect(controlledDeliveryCallback($message, $succeeded, signed: false))
        ->toMatchArray(['accepted' => false, 'error' => 'callback_controlled_identity_mismatch'])
        ->and($message->refresh()->locked_by)->toBe($result['claim_id'])
        ->and($message->destination_action_status)->toBe('failed_final')
        ->and($authority->row($message)->new_status)->toBe('consumed');

    config(['talkto.security.require_signature' => true, 'talkto.security.replay_protection.enabled' => true]);
    expect(controlledDeliveryCallback($message, $succeeded)['status'])->toBe('applied')
        ->and($message->refresh()->overall_status)->toBe('completed')
        ->and($message->locked_by)->toBeNull();
});

function controlledDeliveryFixture(): array
{
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = app(TalktoOutgoingMessageFactory::class)->create('peer', 'inventory.confirm', ['sample' => true], [
        'correlation_id' => 'controlled-callback-correlation',
        'max_attempts' => 1,
    ]);
    (new SendTalktoMessage((int) $message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));
    $message->refresh();
    Http::swap(new Factory);
    $authority = RecoveryAuthorityFixture::install();
    $authority->seed($message);
    app()->instance(TalktoRecoveryAuthority::class, $authority);

    return [$message, $authority, new TalktoRecoveryRequest(
        $message->message_id, 'outgoing', 'recovery-operator', 'service',
        'peer_delivery_reconciled', (string) Str::uuid()
    )];
}

function controlledDeliveryCallback(
    TalktoMessage $message,
    IncomingCommandResultContract $result,
    ?string $correlationId = null,
    array $envelopeEdits = [],
    array $resultEdits = [],
    bool $signed = true,
): array {
    config(['talkto.service' => 'peer']);
    try {
        $builder = app(TalktoResultCallbackEnvelopeBuilder::class);
        $envelope = $builder->buildEnvelope(new TalktoMessage([
            'message_id' => $message->message_id,
            'source_service' => 'testing',
            'target_service' => 'peer',
            'command' => $message->command,
            'correlation_id' => $correlationId ?? $message->correlation_id,
        ]), $result);
        $envelope = array_replace($envelope, $envelopeEdits);
        if ($resultEdits !== []) {
            $envelope['payload'] = array_replace($envelope['payload'], $resultEdits);
            $envelope['payload_hash'] = app(TalktoPayloadHasher::class)->hash($envelope['payload']);
        }
        $headers = $builder->buildHeaders($envelope, gmdate(DATE_ATOM));
        if (! $signed) {
            unset($headers['X-Talkto-Signature']);
        }
    } finally {
        config(['talkto.service' => 'testing']);
    }

    return app(ResultCallbackReceiverContract::class)->receiveResult($envelope, $headers);
}
