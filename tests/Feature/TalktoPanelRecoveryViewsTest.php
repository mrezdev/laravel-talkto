<?php

use Illuminate\Foundation\Auth\User as AuthenticatableUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;

beforeEach(function (): void {
    config([
        'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'talkto.panel.enabled' => true,
        'talkto.panel.actions.recovery_enabled' => true,
        'talkto.panel.authorization.enabled' => false,
        'talkto.panel.route.name' => 'recovery.preview.',
        'talkto.service' => 'panel-recovery',
    ]);

    View::replaceNamespace('talkto', __DIR__.'/../../resources/views');
    Route::prefix('support/talkto')->name('recovery.preview.')->group(__DIR__.'/../../routes/panel.php');
});

test('the recovery form honors the custom panel layout and uses translated accessible inputs', function (): void {
    View::addNamespace('recovery-preview', __DIR__.'/../Fixtures/views');
    config(['talkto.panel.views.layout' => 'recovery-preview::custom-panel-layout']);

    $html = recoveryPanelView()->render();

    expect($html)->toContain(
        'Custom Panel Layout',
        'Controlled recovery',
        '00042',
        'Inspection is read-only',
        'for="recovery-request-id"',
        'id="recovery-request-id" name="request_id"',
        'for="recovery-reason"',
        'id="recovery-reason" name="reason"',
        'name="_token"',
        'Handler safety verified',
        'Inspect recovery',
        '/support/talkto/messages/00042/recovery/inspect',
        '/support/talkto/messages',
    )->not->toContain('Confirm recovery', 'name="operatorId"', 'name="operatorType"', 'talkto::panel.');
});

test('the detail recovery action uses the loaded exact public ID without inspecting the engine', function (): void {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    $this->artisan('migrate')->assertSuccessful();
    $message = recoveryPanelViewMessage('00042', 'failed_final');
    $user = (new AuthenticatableUser)->forceFill(['id' => 12]);
    $this->actingAs($user);
    $gateCalls = [];
    Gate::define('recoverTalktoMessage', function (AuthenticatableUser $principal, string $messageId, string $direction) use (&$gateCalls): bool {
        $gateCalls[] = [$principal->getAuthIdentifier(), $messageId, $direction];

        return true;
    });
    $resolutions = 0;
    app()->bind(TalktoRecoveryContract::class, function () use (&$resolutions): never {
        $resolutions++;

        throw new RuntimeException('The message detail must not inspect recovery.');
    });

    $this->get('/support/talkto/messages/'.$message->getKey())
        ->assertOk()
        ->assertSee('Recover message')
        ->assertSee('/support/talkto/messages/00042/recovery?direction=incoming', false)
        ->assertSee('Retry now')
        ->assertSee('View trace')
        ->assertDontSee('Eligible for recovery');
    expect($gateCalls)->toBe([[12, '00042', 'incoming']])
        ->and($resolutions)->toBe(0);
});

test('the detail recovery action is absent outside the enabled authorized candidate scope', function (bool $enabled, string $status, bool $permitted, string $owner): void {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    $this->artisan('migrate')->assertSuccessful();
    config([
        'talkto.panel.actions.recovery_enabled' => $enabled,
        'talkto.panel.scope.current_service_only' => false,
    ]);
    $message = recoveryPanelViewMessage('original', $status, $owner);
    $this->actingAs((new AuthenticatableUser)->forceFill(['id' => 13]));
    Gate::define('recoverTalktoMessage', fn (): bool => $permitted);

    $this->get('/support/talkto/messages/'.$message->getKey())
        ->assertOk()
        ->assertDontSee('Recover message')
        ->assertSee('Retry now')
        ->assertSee('View trace');
})->with([
    'feature disabled' => [false, 'failed_final', true, 'panel-recovery'],
    'dedicated permission denied' => [true, 'failed_final', false, 'panel-recovery'],
    'successful message' => [true, 'succeeded', true, 'panel-recovery'],
    'message owned elsewhere' => [true, 'failed_final', true, 'other-service'],
]);

test('only eligible inspection renders a separate confirmation and no printable approval fields', function (): void {
    $result = recoveryPanelViewResult('inspect', 'eligible', null);

    $html = recoveryPanelView($result, 'protected-example', [[
        'timestamp' => '2026-11-29T12:15:00+00:00',
        'event' => 'message_recovery_authorized',
        'old_status' => 'failed_final',
        'new_status' => 'failed_final',
        'reason' => 'handler_safety_verified',
        'outcome' => null,
        'meta' => ['reason_text' => 'private audit reason', 'claim_id' => 'private claim'],
    ]])->render();

    expect($html)->toContain(
        'Eligible for recovery',
        'Pre-execution snapshot',
        'Recovery action',
        'It has not been reserved',
        'Confirm recovery',
        'name="confirmation" value="protected-example"',
        '/support/talkto/messages/00042/recovery/execute',
        'Recovery history',
        'Recovery authorized',
        'Handler safety verified',
    )->not->toContain('name="request_id"', 'name="reason"', 'private audit reason', 'private claim', 'talkto::panel.');

    $denied = recoveryPanelView(TalktoRecoveryResultData::fromEngineResult('inspect', [
        'status' => 'denied',
        'eligible' => false,
        'reason' => 'authorization_required',
    ]))->render();

    expect($denied)->toContain('Recovery denied', 'No trusted recovery authority is configured.', 'Recovery history is unavailable')
        ->not->toContain('Approved reason', 'Pre-execution snapshot', 'Confirm recovery', 'name="confirmation"', 'talkto::panel.');
});

test('eligible html inspection shows only a safe translated approved reason before confirmation', function (string $reason, string $label): void {
    $this->actingAs((new AuthenticatableUser)->forceFill(['id' => 12]));
    Gate::define('recoverTalktoMessage', fn (): bool => true);
    $token = Str::random(40);
    $this->withSession(['_token' => $token])->withCookie(config('session.cookie'), session()->getId());
    $requestId = (string) Str::uuid();
    $input = ['direction' => 'incoming', 'request_id' => $requestId, 'reason' => $reason];
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->withArgs(fn (TalktoRecoveryRequest $request): bool => $request->reason === $reason && $request->requestId === $requestId)
        ->andReturn(recoveryPanelViewResult('inspect', 'eligible', null));

    $this->call('POST', '/support/talkto/messages/00042/recovery/inspect', $input, $this->prepareCookiesForRequest(), [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_ACCEPT' => 'text/html',
        'HTTP_X_CSRF_TOKEN' => $token,
    ], http_build_query($input, '', '&', PHP_QUERY_RFC3986))
        ->assertOk()
        ->assertSeeInOrder(['Approved reason', $label, 'Confirm recovery'])
        ->assertSee('name="confirmation"', false)
        ->assertSee('Start a new inspection')
        ->assertDontSee($reason)
        ->assertDontSee($requestId)
        ->assertDontSee('name="reason"', false)
        ->assertDontSee('name="request_id"', false)
        ->assertDontSee('talkto::panel.');
})->with([
    'peer delivery reconciled' => ['peer_delivery_reconciled', 'Peer delivery reconciled'],
    'peer idempotency verified' => ['peer_idempotency_verified', 'Peer idempotency verified'],
    'callback delivery reconciled' => ['callback_delivery_reconciled', 'Callback delivery reconciled'],
    'handler safety verified' => ['handler_safety_verified', 'Handler safety verified'],
    'custom reason' => ['private reason recorded offline', 'The custom reason is recorded in the authorized approval.'],
]);

test('recovery results describe transport and handler outcomes without implying unsupported success', function (string $status, string $reason, string $heading, string $description): void {
    $html = recoveryPanelView(recoveryPanelViewResult('recover', $status, $reason))->render();

    expect($html)->toContain($heading, $description, 'Pre-execution snapshot', 'Execution evidence', 'Not established')
        ->not->toContain('Recovery successful', 'Confirm recovery', 'name="confirmation"', 'Inspect recovery', 'talkto::panel.');
})->with([
    'transport' => ['completed', 'transport_completed', 'Transport completed', 'The destination business result has not been confirmed.'],
    'handler' => ['completed', 'handler_completed', 'Handler completed', 'Source callback delivery may still be pending.'],
    'skipped' => ['completed', 'handler_skipped', 'Handler skipped', 'The handler returned a skipped result.'],
    'destination' => ['completed', 'destination_result_confirmed', 'Destination success confirmed', 'An authenticated result confirmed successful destination processing.'],
    'failed' => ['failed', 'handler_failed', 'Handler failed', 'The handler returned a known failure.'],
    'dispatch failure' => ['dispatch_failed', 'not_published', 'Recovery dispatch failed', 'The engine confirmed that the recovery job was not published.'],
]);

test('an investigation shows transport completion and a destination failure as separate evidence', function (): void {
    $result = recoveryPanelViewResult('recover', 'investigation_required', 'destination_outcome_unknown', [
        'transport_outcome' => 'transport_completed',
        'destination_outcome' => 'destination_failure_reported',
        'destination_status' => 'failed_final',
        'http_status' => 202,
        'transport_response_received' => true,
    ]);

    expect(recoveryPanelView($result, history: [])->render())->toContain(
        'role="alert"',
        'Investigation required',
        'Recovery may already have executed',
        'Pre-execution snapshot',
        'Previously evaluated action',
        'Process the original incoming message on the destination service',
        'Execution evidence',
        'Transport outcome',
        'Transport completed',
        'Destination outcome',
        'Destination failure reported',
        '202',
        'Entries may have been pruned',
    )->not->toContain('Recovery action', 'Destination success confirmed', 'Confirm recovery', 'Inspect recovery', 'name="confirmation"', 'Retry now', 'talkto::panel.');
});

test('recovery links to the old detail route only after disclosure and without numeric key ambiguity', function (): void {
    $result = recoveryPanelViewResult('inspect', 'eligible', null);

    expect(recoveryPanelView($result, messageId: 'original-42')->render())
        ->toContain('/support/talkto/messages/original-42"', 'Back to message')
        ->and(recoveryPanelView($result)->render())
        ->not->toContain('/support/talkto/messages/00042"')
        ->toContain('Back to messages')
        ->and(recoveryPanelView(messageId: 'original-42')->render())
        ->not->toContain('/support/talkto/messages/original-42"')
        ->toContain('Back to messages');
});

function recoveryPanelView(?TalktoRecoveryResultData $result = null, ?string $confirmation = null, ?array $history = null, string $messageId = '00042'): Illuminate\View\View
{
    return view('talkto::panel.messages.recovery', [
        'messageId' => $messageId,
        'direction' => 'incoming',
        'result' => $result,
        'confirmation' => $confirmation,
        'history' => $history,
        'error' => null,
    ]);
}

function recoveryPanelViewResult(string $operation, string $status, ?string $reason, array $extra = []): TalktoRecoveryResultData
{
    return TalktoRecoveryResultData::fromEngineResult($operation, $extra + [
        'status' => $status,
        'reason' => $reason,
        'eligible' => $status === 'eligible',
        'authority_permitted' => true,
        'message_exists' => true,
        'direction' => 'incoming',
        'overall_status' => 'failed_final',
        'destination_action_status' => 'failed_final',
        'category' => 'incoming_handler',
        'action' => 'process_original',
        'allowance' => ['exists' => true, 'consumed' => $operation === 'recover'],
    ]);
}

function recoveryPanelViewMessage(string $messageId, string $status, string $owner = 'panel-recovery'): TalktoMessage
{
    return TalktoMessage::query()->create([
        'message_id' => $messageId,
        'direction' => 'incoming',
        'source_service' => 'source-service',
        'target_service' => $owner,
        'command' => 'reviews.original',
        'payload' => [],
        'payload_hash' => 'fixture-'.$messageId,
        'overall_status' => $status,
        'destination_action_status' => $status,
    ]);
}
