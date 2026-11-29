<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Models\TalktoEvent;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;

beforeEach(function (): void {
    $this->bootRecoverySecurityApp = function (bool $panelEnabled = true): void {
        $enabled = $panelEnabled ? 'true' : 'false';
        putenv('TALKTO_PANEL_ENABLED='.$enabled);
        $_ENV['TALKTO_PANEL_ENABLED'] = $_SERVER['TALKTO_PANEL_ENABLED'] = $enabled;
        $this->refreshApplication();

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'talkto.service' => 'testing',
            'session.driver' => 'array',
        ]);
        Gate::define('viewTalktoPanel', fn (Authenticatable $actor): bool => true);
        Gate::define('recoverTalktoMessage', fn (Authenticatable $actor, string $messageId, string $direction): bool => true);
    };
    $this->migrateRecoverySecuritySchema = function (): void {
        $this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');
        $this->artisan('migrate')->assertSuccessful();
    };

    ($this->bootRecoverySecurityApp)();
});

afterEach(function (): void {
    putenv('TALKTO_PANEL_ENABLED');
    unset($_ENV['TALKTO_PANEL_ENABLED'], $_SERVER['TALKTO_PANEL_ENABLED']);
});

test('panel recovery is unavailable when the panel never registered its routes', function (): void {
    ($this->bootRecoverySecurityApp)(false);
    config(['talkto.panel.actions.recovery_enabled' => true]);

    expect(Route::has('talkto.panel.messages.recovery.show'))->toBeFalse();
    $this->getJson(panelRecoverySecurityUrl('recovery-target').'?direction=incoming')->assertNotFound();
});

test('registered recovery routes check the disabled feature before resolving recovery', function (string $mode): void {
    $token = panelRecoverySecurityBrowser($this);
    $resolutions = 0;
    $this->app->bind(TalktoRecoveryContract::class, function () use (&$resolutions): never {
        $resolutions++;

        throw new LogicException('Disabled recovery should not resolve the contract.');
    });

    expect(config('talkto.panel.actions.recovery_enabled'))->toBeFalse();
    if ($mode === 'older-published-config') {
        $actions = config('talkto.panel.actions');
        unset($actions['recovery_enabled'], $actions['recovery_gate']);
        config(['talkto.panel.actions' => $actions]);
    } elseif ($mode === 'compiled-routes') {
        config(['talkto.panel.actions.recovery_enabled' => true]);
        Route::setCompiledRoutes(Route::getRoutes()->compile());
        config(['talkto.panel.actions.recovery_enabled' => false]);
    }

    $base = panelRecoverySecurityUrl('recovery-target');
    $this->getJson($base.'?direction=incoming')->assertNotFound()->assertHeaderContains('Cache-Control', 'no-store');
    $this->postJson($base.'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertNotFound()
        ->assertHeaderContains('Cache-Control', 'no-store');
    $this->postJson($base.'/execute', ['direction' => 'incoming', 'confirmation' => 'not-a-confirmation'], ['X-CSRF-TOKEN' => $token])
        ->assertNotFound()
        ->assertHeaderContains('Cache-Control', 'no-store');

    expect($resolutions)->toBe(0);
})->with(['default', 'older-published-config', 'compiled-routes']);

test('a previously registered route cannot recover when the panel is turned off', function (): void {
    config(['talkto.panel.enabled' => false, 'talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    $this->mock(TalktoRecoveryContract::class)->shouldNotReceive('inspect');

    $this->postJson(panelRecoverySecurityUrl('recovery-target').'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertNotFound()
        ->assertHeaderContains('Cache-Control', 'no-store');
});

test('opening the recovery form does not look up the message or resolve the public recovery service', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    panelRecoverySecurityBrowser($this);
    $resolutions = 0;
    $this->app->bind(TalktoRecoveryContract::class, function () use (&$resolutions): never {
        $resolutions++;

        throw new LogicException('Opening the form should not resolve the contract.');
    });

    DB::enableQueryLog();

    $this->getJson(panelRecoverySecurityUrl('unlooked-up-message').'?direction=incoming')
        ->assertOk()
        ->assertJsonPath('result', null)
        ->assertJsonPath('history', null)
        ->assertHeaderContains('Cache-Control', 'no-store');

    expect(DB::getQueryLog())->toBe([])
        ->and($resolutions)->toBe(0);
});

test('the dedicated recovery permission is mandatory independently of panel and ordinary action access', function (string $scenario): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    $this->mock(TalktoRecoveryContract::class)->shouldNotReceive('inspect');

    if ($scenario === 'panel access denied') {
        Gate::define('viewTalktoPanel', fn (): bool => false);
    } elseif ($scenario === 'no dedicated gate') {
        Gate::define('retryTalktoMessage', fn (): bool => true);
        Gate::before(fn (): bool => true);
        config(['talkto.panel.actions.recovery_gate' => 'missingRecoveryAbility']);
    } else {
        Gate::define('recoverTalktoMessage', fn (): bool => false);
        config(['talkto.panel.authorization.enabled' => $scenario !== 'panel authorization disabled']);
    }

    $this->postJson(panelRecoverySecurityUrl('recovery-target').'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertForbidden()
        ->assertHeaderContains('Cache-Control', 'no-store');
})->with(['panel access denied', 'no dedicated gate', 'gate denied', 'panel authorization disabled']);

test('the recovery gate sees the exact public identifier and direction before public inspection', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true, 'talkto.panel.actions.recovery_gate' => 'recoverSpecificExchange']);
    $token = panelRecoverySecurityBrowser($this);
    $gateChecks = [];
    Gate::define('recoverSpecificExchange', function (Authenticatable $operator, string $messageId, string $direction) use (&$gateChecks): bool {
        $gateChecks[] = [$operator->getAuthIdentifier(), $messageId, $direction];

        return $messageId === '007' && $direction === 'incoming';
    });
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->withArgs(fn (TalktoRecoveryRequest $request): bool => $request->messageId === '007' && $request->direction === 'incoming')
        ->andReturn(panelRecoverySecurityEligible());

    $this->postJson(panelRecoverySecurityUrl('007').'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])->assertOk();
    $this->postJson(panelRecoverySecurityUrl('7').'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])->assertForbidden();
    $this->postJson(panelRecoverySecurityUrl('007').'/inspect', panelRecoverySecurityInput(['direction' => 'outgoing']), ['X-CSRF-TOKEN' => $token])->assertForbidden();

    expect($gateChecks)->toBe([
        ['ops-42', '007', 'incoming'],
        ['ops-42', '7', 'incoming'],
        ['ops-42', '007', 'outgoing'],
    ]);
});

test('recovery posts require a real session csrf token for html and json', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    $base = panelRecoverySecurityUrl('recovery-target');
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->andReturn(panelRecoverySecurityEligible())
        ->getMock()->shouldNotReceive('recover');

    $this->postJson($base.'/inspect', panelRecoverySecurityInput())->assertStatus(419)->assertHeaderContains('Cache-Control', 'no-store');
    $this->post($base.'/inspect', panelRecoverySecurityInput(['_token' => 'wrong-csrf-token']))->assertStatus(419);
    $response = $this->postJson($base.'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])->assertOk();
    $confirmation = $response->json('confirmation');
    expect($confirmation)->toBeString();

    $this->postJson($base.'/execute', ['direction' => 'incoming', 'confirmation' => $confirmation])
        ->assertStatus(419)
        ->assertHeaderContains('Cache-Control', 'no-store');
    $this->postJson($base.'/execute', ['direction' => 'incoming', 'confirmation' => $confirmation], ['X-CSRF-TOKEN' => 'wrong-csrf-token'])
        ->assertStatus(419)
        ->assertHeaderContains('Cache-Control', 'no-store');

    $this->getJson($base.'/execute?direction=incoming')->assertStatus(405);
    $this->getJson($base.'/inspect?direction=incoming')->assertStatus(405);
});

test('custom panel routes retain their domain prefix name and session protection', function (): void {
    config([
        'talkto.panel.actions.recovery_enabled' => true,
        'talkto.panel.route.name' => 'operator.tools.',
        'talkto.panel.route.middleware' => ['auth:operators'],
        'auth.guards.operators' => ['driver' => 'session', 'provider' => 'users'],
    ]);
    panelRecoverySecurityMount(['auth:operators']);
    $token = panelRecoverySecurityBrowser($this, guard: 'operators');
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->andReturn(panelRecoverySecurityEligible());
    $uri = route('operator.tools.messages.recovery.inspect', ['message' => 'recovery-target']);

    expect($uri)->toContain('panel.talkto.test/operator-tools/messages/recovery-target/recovery/inspect');
    $this->postJson($uri, panelRecoverySecurityInput())->assertStatus(419);
    $this->postJson($uri, panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])->assertOk();
});

test('a custom panel without auth middleware still requires an authenticated recovery principal', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true, 'talkto.panel.authorization.enabled' => false]);
    panelRecoverySecurityMount(['web']);
    $token = panelRecoverySecurityBrowser($this, actor: null);
    $this->mock(TalktoRecoveryContract::class)->shouldNotReceive('inspect', 'recover');

    $this->postJson(route('operator.tools.messages.recovery.inspect', ['message' => 'recovery-target']), panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertForbidden()
        ->assertHeaderContains('Cache-Control', 'no-store');
    $this->postJson(route('operator.tools.messages.recovery.execute', ['message' => 'recovery-target']), ['direction' => 'incoming', 'confirmation' => 'missing'], ['X-CSRF-TOKEN' => $token])
        ->assertForbidden()
        ->assertHeaderContains('Cache-Control', 'no-store');
});

test('recovery fails closed if the host replaces the web middleware with a stack without sessions', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true, 'app.debug' => true]);
    $this->actingAs(new GenericUser(['id' => 'ops-42']));
    $this->app->make(Kernel::class);
    Route::middlewareGroup('web', []);
    $this->mock(TalktoRecoveryContract::class)->shouldNotReceive('inspect', 'recover');

    $this->getJson(panelRecoverySecurityUrl('recovery-target').'?direction=incoming')
        ->assertForbidden()
        ->assertExactJson(['error' => 'runtime_unavailable'])
        ->assertHeaderContains('Cache-Control', 'no-store');
});

test('recovery does not expose debug details from inherited authorization middleware', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true, 'app.debug' => true]);
    panelRecoverySecurityMount(['web', PanelRecoveryPrivateDenialMiddleware::class]);
    panelRecoverySecurityBrowser($this);
    $this->mock(TalktoRecoveryContract::class)->shouldNotReceive('inspect', 'recover');

    $this->getJson(route('operator.tools.messages.recovery.show', ['message' => 'recovery-target', 'direction' => 'incoming']))
        ->assertForbidden()->assertExactJson(['error' => 'forbidden'])
        ->assertHeaderContains('Cache-Control', 'no-store');
});

final class PanelRecoveryPrivateDenialMiddleware
{
    public function handle(): never
    {
        abort(403, 'Synthetic private authorization context.');
    }
}

test('recovery rejects unconfirmed or changed execution context before reaching the engine', function (string $case): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->andReturn(panelRecoverySecurityEligible())
        ->getMock()->shouldNotReceive('recover');

    $base = panelRecoverySecurityUrl('recovery-target');
    $response = $this->postJson($base.'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])->assertOk();
    $confirmation = $response->json('confirmation');
    expect($confirmation)->toBeString();
    $body = ['direction' => 'incoming', 'confirmation' => $confirmation];
    $uri = $base.'/execute';

    match ($case) {
        'missing' => $body = ['direction' => 'incoming', 'eligible' => true],
        'forged' => $body['confirmation'] = 'forged-token',
        'tampered' => $body['confirmation'] = substr_replace($confirmation, $confirmation[20] === 'A' ? 'B' : 'A', 20, 1),
        'expired' => $this->travel(6)->minutes(),
        'message' => $uri = panelRecoverySecurityUrl('other-message').'/execute',
        'direction' => $body['direction'] = 'outgoing',
        'reason' => $body['reason'] = 'new reason after inspection',
        'approval' => $body['request_id'] = (string) Str::uuid(),
        'actor' => $this->actingAs(new GenericUser(['id' => 'ops-other'])),
        'session' => $token = panelRecoverySecurityBrowser($this, newSession: true),
        'service' => config(['talkto.service' => 'different-service']),
        'revoked permission' => Gate::define('recoverTalktoMessage', fn (): bool => false),
    };

    $this->postJson($uri, $body, ['X-CSRF-TOKEN' => $token])
        ->assertStatus($case === 'revoked permission' ? 403 : 422)
        ->assertHeaderContains('Cache-Control', 'no-store');
})->with(['missing', 'forged', 'tampered', 'expired', 'message', 'direction', 'reason', 'approval', 'actor', 'session', 'service', 'revoked permission']);

test('recovery never uses a client operator assertion or trims a host approved reason', function (bool $json): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    $reason = '  Approved investigation detail  ';
    $requestId = (string) Str::uuid();
    $observed = null;
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->andReturnUsing(function (TalktoRecoveryRequest $request) use (&$observed): TalktoRecoveryResultData {
            $observed = $request;

            return panelRecoverySecurityEligible();
        })
        ->getMock()->shouldReceive('recover')->once()
        ->withArgs(fn (TalktoRecoveryRequest $request): bool => $request->reason === $reason
            && $request->requestId === $requestId && $request->operatorId === 'ops-42' && $request->operatorType === 'user')
        ->andReturn(TalktoRecoveryResultData::fromEngineResult('recover', ['status' => 'denied', 'reason' => 'authorization_denied']));

    $base = panelRecoverySecurityUrl('recovery-target');
    $input = panelRecoverySecurityInput([
        'reason' => $reason,
        'request_id' => $requestId,
        'operator_id' => 'another-operator',
        'operator_type' => 'cli',
    ]);
    $uri = $base.'/inspect?operatorId=other-user';
    $response = $json
        ? $this->postJson($uri, $input, ['X-CSRF-TOKEN' => $token, 'X-Operator-Id' => 'header-operator'])
        : $this->call('POST', $uri, $input, $this->prepareCookiesForRequest(), [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
            'HTTP_X_OPERATOR_ID' => 'header-operator',
        ], http_build_query($input, '', '&', PHP_QUERY_RFC3986));
    $response->assertOk()
        ->assertDontSee($reason)
        ->assertDontSee($requestId)
        ->assertDontSee('another-operator');
    expect($observed?->operatorId)->toBe('ops-42')
        ->and($observed?->operatorType)->toBe('user')
        ->and($observed?->reason)->toBe($reason)
        ->and($observed?->requestId)->toBe($requestId);

    $this->postJson($base.'/execute', [
        'direction' => 'incoming',
        'confirmation' => $response->json('confirmation'),
        'operatorId' => 'other-actor',
        'operatorType' => 'service',
    ], ['X-CSRF-TOKEN' => $token])->assertForbidden();
})->with([true, false]);

test('the reason and approval must stay out of the query string and validation session', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    $this->mock(TalktoRecoveryContract::class)->shouldNotReceive('inspect');
    $private = 'sensitive draft reason';
    $base = panelRecoverySecurityUrl('recovery-target');

    $this->get($base.'?'.http_build_query(['direction' => 'incoming', 'reason' => $private]))
        ->assertUnprocessable()
        ->assertDontSee($private);
    expect((string) session()->previousUrl())->not->toContain($private, rawurlencode($private), urlencode($private));

    $this->postJson($base.'/inspect?'.http_build_query(['reason' => $private]), panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertUnprocessable()
        ->assertDontSee($private)
        ->assertHeaderContains('Cache-Control', 'no-store');
    $this->post($base.'/inspect', panelRecoverySecurityInput([
        'request_id' => 'invalid',
        'reason' => $private,
        '_token' => $token,
    ]))
        ->assertUnprocessable()
        ->assertDontSee($private)
        ->assertHeaderContains('Cache-Control', 'no-store')
        ->assertSessionMissing('_old_input');
});

test('host authority denial performs no message lookup nor recovery history lookup', function (string $mode): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    if ($mode !== 'unbound') {
        $authority = new RecoveryAuthorityFixture(DB::connection());
        $authority->operatorId = 'ops-42';
        $authority->operatorType = $mode === 'cli-only' ? 'cli' : 'user';
        $authority->inspectionAllowed = $mode === 'cli-only';
        $this->app->instance(TalktoRecoveryAuthority::class, $authority);
    }

    DB::enableQueryLog();

    $this->postJson(panelRecoverySecurityUrl('possibly-sensitive-message').'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertForbidden()
        ->assertJsonPath('result.reason', $mode === 'unbound' ? 'authorization_required' : 'authorization_denied')
        ->assertJsonPath('result.snapshot', null)
        ->assertJsonPath('history', null)
        ->assertJsonPath('confirmation', null)
        ->assertHeaderContains('Cache-Control', 'no-store');
    expect(DB::getQueryLog())->toBe([]);
})->with(['unbound', 'may-inspect-denied', 'cli-only']);

test('execution rechecks host authority even after a panel confirmation was issued', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->andReturn(panelRecoverySecurityEligible());

    $base = panelRecoverySecurityUrl('recovery-target');
    $confirmation = $this->postJson($base.'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertOk()
        ->json('confirmation');

    $this->app->forgetInstance(TalktoRecoveryContract::class);
    $this->postJson($base.'/execute', ['direction' => 'incoming', 'confirmation' => $confirmation], ['X-CSRF-TOKEN' => $token])
        ->assertForbidden()
        ->assertJsonPath('result.reason', 'authorization_required')
        ->assertJsonPath('result.snapshot', null)
        ->assertJsonPath('history', null)
        ->assertHeaderContains('Cache-Control', 'no-store');
});

test('recovery never substitutes a numeric database key or executes for a foreign service on a central panel', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true, 'talkto.panel.scope.current_service_only' => false]);
    $token = panelRecoverySecurityBrowser($this);
    ($this->migrateRecoverySecuritySchema)();
    $authority = RecoveryAuthorityFixture::install();
    $authority->operatorId = 'ops-42';
    $authority->operatorType = 'user';
    $this->app->instance(TalktoRecoveryAuthority::class, $authority);

    $message = panelRecoverySecurityMessage('opaque-secret-neighbor');
    $foreign = panelRecoverySecurityMessage('foreign-message', 'different-service');
    $this->getJson('/talkto/messages/'.$foreign->message_id)->assertOk();

    $this->postJson(panelRecoverySecurityUrl((string) $message->id).'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertNotFound()
        ->assertJsonPath('result.reason', 'message_not_found')
        ->assertJsonPath('history', null)
        ->assertDontSee('opaque-secret-neighbor');

    $this->postJson(panelRecoverySecurityUrl($foreign->message_id).'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertJsonPath('result.reason', 'wrong_service')
        ->assertJsonPath('result.snapshot', null)
        ->assertJsonPath('confirmation', null)
        ->assertJsonPath('history', null)
        ->assertHeaderContains('Cache-Control', 'no-store');
});

test('recovery failures do not leak implementation errors or permit retrying the response automatically', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $token = panelRecoverySecurityBrowser($this);
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->andReturn(panelRecoverySecurityEligible())
        ->getMock()->shouldReceive('recover')->once()
        ->andThrow(new RuntimeException('Private execution stack trace and credentials'));

    $base = panelRecoverySecurityUrl('recovery-target');
    $confirmation = $this->postJson($base.'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])->assertOk()->json('confirmation');
    $this->postJson($base.'/execute', ['direction' => 'incoming', 'confirmation' => $confirmation], ['X-CSRF-TOKEN' => $token])
        ->assertStatus(409)
        ->assertJsonPath('confirmation', null)
        ->assertDontSee('Private execution stack trace and credentials')
        ->assertHeaderContains('Cache-Control', 'no-store');
});

test('recovery history is bounded and limited to the authorized request actor and original message', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    ($this->migrateRecoverySecuritySchema)();
    $token = panelRecoverySecurityBrowser($this);
    $this->mock(TalktoRecoveryContract::class)
        ->shouldReceive('inspect')->once()
        ->andReturn(panelRecoverySecurityEligible());
    $message = panelRecoverySecurityMessage('history-target');
    $other = panelRecoverySecurityMessage('unrelated-history-target');
    $requestId = (string) Str::uuid();
    $meta = [
        'request_id' => $requestId,
        'operator_id' => 'ops-42',
        'operator_type' => 'user',
        'recovery_fingerprint' => TalktoRecoveryIdentity::fromMessage($message)->fingerprint,
        'reason' => 'handler_safety_verified',
        'outcome' => 'handler_completed',
        'reason_reference' => 'private-approved-reason-reference',
        'claim_id' => 'private-recovery-claim',
        'allowance_id' => 'private-allowance-key',
        'payload' => 'sample-secret-payload',
    ];
    $attributes = [
        'talkto_message_id' => $message->id,
        'message_id' => $message->message_id,
        'service_name' => 'testing',
        'event_type' => 'message_recovery_completed',
        'old_status' => 'failed_final',
        'new_status' => 'succeeded',
        'meta' => $meta,
    ];

    foreach (range(1, 25) as $second) {
        $event = TalktoEvent::query()->create($attributes);
        $event->forceFill(['created_at' => now()->subMinutes(5)->addSeconds($second)])->save();
    }

    $wrongEvent = ['event_type' => 'message_recovery_failed', 'new_status' => 'failed_final'];
    foreach ([
        [...$wrongEvent, 'meta' => [...$meta, 'operator_id' => 'ops-elsewhere']],
        [...$wrongEvent, 'meta' => [...$meta, 'operator_type' => 'cli']],
        [...$wrongEvent, 'meta' => [...$meta, 'request_id' => (string) Str::uuid()]],
        [...$wrongEvent, 'meta' => [...$meta, 'recovery_fingerprint' => str_repeat('b', 64)]],
        [...$wrongEvent, 'talkto_message_id' => $other->id],
        [...$wrongEvent, 'message_id' => $other->message_id],
        [...$wrongEvent, 'service_name' => 'another-service'],
        ['event_type' => 'message_received'],
    ] as $decoy) {
        TalktoEvent::query()->create([...$attributes, ...$decoy]);
    }

    $response = $this->postJson(panelRecoverySecurityUrl($message->message_id).'/inspect', panelRecoverySecurityInput(['request_id' => $requestId]), ['X-CSRF-TOKEN' => $token])
        ->assertOk()
        ->assertHeaderContains('Cache-Control', 'no-store')
        ->assertJsonCount(20, 'history');

    $events = $response->json('history');
    foreach ($events as $event) {
        expect($event['event'])->toBe('message_recovery_completed')
            ->and($event['old_status'])->toBe('failed_final')
            ->and($event['new_status'])->toBe('succeeded')
            ->and(array_intersect(
                array_keys($event),
                ['claim_id', 'request_id', 'operator_id', 'operator_type', 'allowance_id', 'reason_reference', 'meta', 'recovery_fingerprint', 'payload'],
            ))->toBe([]);
    }

    expect($response->getContent())->not->toContain(
        $requestId, $meta['recovery_fingerprint'], $meta['reason_reference'], $meta['allowance_id'], $meta['claim_id'], $meta['payload'],
    );
});

test('an invalid authenticated identifier fails closed without substituting personal information', function (): void {
    config(['talkto.panel.actions.recovery_enabled' => true]);
    $invalidId = 'operator@example.test';
    $token = panelRecoverySecurityBrowser($this, actor: $invalidId);
    $this->mock(TalktoRecoveryContract::class)->shouldNotReceive('inspect', 'recover');

    $this->postJson(panelRecoverySecurityUrl('recovery-target').'/inspect', panelRecoverySecurityInput(), ['X-CSRF-TOKEN' => $token])
        ->assertForbidden()
        ->assertDontSee($invalidId);
});

function panelRecoverySecurityBrowser(object $test, ?string $actor = 'ops-42', string $guard = 'web', bool $newSession = false): string
{
    if ($actor !== null) {
        $test->actingAs(new GenericUser(['id' => $actor]), $guard);
    }
    if ($newSession) {
        session()->setId(Str::random(40));
    }
    $token = Str::random(40);
    $test->withSession(['_token' => $token])->withCookie(config('session.cookie'), session()->getId())->withCredentials();

    return $token;
}

function panelRecoverySecurityMount(array $middleware): void
{
    Route::prefix('operator-tools')->domain('panel.talkto.test')->name('operator.tools.')
        ->middleware($middleware)->group(dirname(__DIR__, 2).'/routes/panel.php');
}

function panelRecoverySecurityUrl(string $messageId): string
{
    return '/talkto/messages/'.rawurlencode($messageId).'/recovery';
}

function panelRecoverySecurityInput(array $attributes = []): array
{
    return array_replace([
        'direction' => 'incoming',
        'request_id' => (string) Str::uuid(),
        'reason' => 'handler_safety_verified',
    ], $attributes);
}

function panelRecoverySecurityEligible(): TalktoRecoveryResultData
{
    return TalktoRecoveryResultData::fromEngineResult('inspect', [
        'status' => 'eligible',
        'eligible' => true,
        'authority_permitted' => true,
        'message_exists' => true,
        'category' => 'incoming_handler',
        'action' => 'process_original',
        'direction' => 'incoming',
        'overall_status' => 'failed_final',
        'destination_action_status' => 'failed_final',
        'allowance' => ['exists' => true, 'consumed' => false],
    ]);
}

function panelRecoverySecurityMessage(string $id, string $service = 'testing'): TalktoMessage
{
    return TalktoMessage::query()->create([
        'message_id' => $id,
        'correlation_id' => 'test-panel-recovery-correlation',
        'direction' => 'incoming',
        'source_service' => 'peer',
        'target_service' => $service,
        'command' => 'domain.sync',
        'payload' => ['private' => 'not-for-panel-recovery'],
        'payload_hash' => hash('sha256', 'test'),
        'schema_version' => 1,
        'overall_status' => 'failed_final',
        'destination_action_status' => 'failed_final',
        'failed_at' => now(),
    ])->refresh();
}
