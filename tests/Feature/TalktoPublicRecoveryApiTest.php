<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\IncomingCommandResultContract;
use Mrezdev\LaravelTalkto\Contracts\ResultCallbackReceiverContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoHttpClient;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Facades\Talkto;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\LaravelTalktoServiceProvider;
use Mrezdev\LaravelTalkto\Models\TalktoDeadLetter;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\LaravelTalktoHttpClient;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory;
use Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher;
use Mrezdev\LaravelTalkto\Services\TalktoRecovery;
use Mrezdev\LaravelTalkto\Services\TalktoReliableCallbackService;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackMessageFactory;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchTestHooks;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;

beforeEach(function (): void {
    PublicRecoveryInventoryHandler::$calls = 0;
    PublicRecoveryInventoryHandler::$outcome = 'failed';
    config([
        'queue.default' => 'sync',
        'talkto.dead_letter.enabled' => false,
        'talkto.retry.max_attempts' => 1,
        'talkto.outgoing.peer' => ['url' => 'https://peer.invalid', 'secret' => 'synthetic-public-recovery-test-key'],
        'talkto.outgoing.testing' => ['url' => 'https://testing.invalid', 'secret' => 'synthetic-public-recovery-test-key'],
        'talkto.incoming.peer' => [
            'secret' => 'synthetic-public-recovery-test-key',
            'allowed_commands' => ['talkto.result' => ['driver' => 'none']],
        ],
        'talkto.incoming.handlers' => ['inventory.confirm' => PublicRecoveryInventoryHandler::class],
    ]);

    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    expect($this->artisan('migrate')->run())->toBe(0);
});

afterEach(fn () => TalktoDispatchTestHooks::reset());

test('package discovery registers recovery without resolving the host authority or replacing the transport facade', function (): void {
    expect(app()->bound(TalktoRecoveryAuthority::class))->toBeFalse()
        ->and(app(TalktoHttpClient::class))->toBeInstanceOf(LaravelTalktoHttpClient::class)
        ->and(Talkto::isFake())->toBeFalse();

    $manifestPath = tempnam(sys_get_temp_dir(), 'talkto-discovery-');
    $files = Mockery::mock(Filesystem::class)->makePartial();
    try {
        $path = dirname(__DIR__, 2);
        $package = json_decode(file_get_contents($path.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest = new PackageManifest($files, $path, $manifestPath);
        $installed = $manifest->vendorPath.'/composer/installed.json';
        $files->shouldReceive('exists')->with($installed)->once()->andReturnTrue();
        $files->shouldReceive('get')->with($installed)->once()->andReturn(json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR));
        $manifest->build();
        expect($manifest->providers())->toBe([LaravelTalktoServiceProvider::class]);

        $authorityResolutions = 0;
        $authority = RecoveryAuthorityFixture::install();
        $authority->inspectionAllowed = false;
        app()->bind(TalktoRecoveryAuthority::class, function () use (&$authorityResolutions, $authority): TalktoRecoveryAuthority {
            $authorityResolutions++;

            return $authority;
        });

        app()->register($manifest->providers()[0], force: true);
        $recovery = app(TalktoRecoveryContract::class);
        expect($recovery)->toBeInstanceOf(TalktoRecovery::class)
            ->and($authorityResolutions)->toBe(0);

        Talkto::fake();
        Talkto::assertNothingSent();
        expect(Talkto::isFake())->toBeTrue()
            ->and(app(TalktoRecoveryContract::class))->toBeInstanceOf(TalktoRecovery::class)
            ->and($authorityResolutions)->toBe(0)
            ->and($recovery->inspect(publicRecoveryRequest('opaque-message'))->reason)->toBe('authorization_denied')
            ->and($recovery->inspect(publicRecoveryRequest('opaque-message'))->reason)->toBe('authorization_denied')
            ->and($authorityResolutions)->toBe(2);
        Talkto::assertNothingSent();
    } finally {
        unlink($manifestPath);
    }
});

test('a public recovery request preserves its approved identifiers and exact reason', function (): void {
    $uuid = '42E680D9-C537-4D74-AC16-E6AA46A085C1';
    $request = new TalktoRecoveryRequest('public-01', 'incoming', 'on-call:operator-1', 'user', '  Existing approved reason  ', $uuid);

    expect($request->requestId)->toBe(strtolower($uuid))
        ->and($request->messageId)->toBe('public-01')
        ->and($request->direction)->toBe('incoming')
        ->and($request->operatorType)->toBe('user')
        ->and($request->operatorId)->toBe('on-call:operator-1')
        ->and($request->reason)->toBe('  Existing approved reason  ');
});

test('invalid public recovery requests are rejected before recovery can be called', function (array $input): void {
    $input += [
        'messageId' => 'opaque-message',
        'direction' => 'outgoing',
        'operatorId' => 'recovery-operator',
        'operatorType' => 'service',
        'reason' => 'peer_delivery_reconciled',
        'requestId' => (string) Str::uuid(),
    ];

    expect(fn () => new TalktoRecoveryRequest(...$input))->toThrow(InvalidArgumentException::class);
})->with([
    'message ID' => [['messageId' => "invalid message\n"]],
    'direction' => [['direction' => 'all']],
    'operator reference' => [['operatorId' => 'operator@example.invalid']],
    'operator type' => [['operatorType' => 'guest']],
    'empty reason' => [['reason' => '  ']],
    'long reason' => [['reason' => str_repeat('x', 201)]],
    'request UUID' => [['requestId' => 'not-a-uuid']],
]);

test('the recovery contract discloses nothing and performs no storage lookup without inspection authority', function (bool $bound): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = publicRecoveryFailedTransport();
    if ($bound) {
        $authority = publicRecoveryAuthority($message);
        $authority->inspectionAllowed = false;
    }

    DB::enableQueryLog();
    try {
        $service = app(TalktoRecoveryContract::class);
        $request = publicRecoveryRequest($message);
        foreach ([$service->inspect($request), $service->recover($request)] as $result) {
            expect($result->isDenied())->toBeTrue()
                ->and($result->reason)->toBe($bound ? 'authorization_denied' : 'authorization_required')
                ->and($result->snapshot)->toBeNull()
                ->and($result->category)->toBeNull()
                ->and($result->action)->toBeNull()
                ->and($result->allowanceConsumed)->toBeNull()
                ->and(json_encode($result->toArray(), JSON_THROW_ON_ERROR))->not->toContain(
                    $message->message_id, 'inventory.confirm', 'failed_final', 'recovery-operator'
                );
        }
        expect(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    Http::assertSentCount(1);
})->with(['no authority' => [false], 'inspection denied' => [true]]);

test('public inspection preserves guarded denial reasons and never dispatches work', function (string $case, string $reason, bool $disclosed): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = publicRecoveryFailedTransport();
    if ($case === 'wrong service') {
        $message->forceFill(['source_service' => 'other-service'])->save();
    }
    $authority = publicRecoveryAuthority(in_array($case, ['missing allowance', 'missing message'], true) ? null : $message);
    match ($case) {
        'not authorized' => $authority->authorized = false,
        'investigation' => $message->forceFill(['locked_by' => TalktoReliableCallbackService::LOCK_PREFIX.'case'])->save(),
        'runtime' => config(['talkto.recovery.queue_connection' => 'missing-sync-route']),
        default => null,
    };

    $request = publicRecoveryRequest($case === 'missing message' ? 'missing-public-identifier' : $message);
    $before = publicRecoveryStoredRows();
    $result = app(TalktoRecoveryContract::class)->inspect($request);
    expect($result->isDenied())->toBeTrue()
        ->and($result->reason)->toBe($reason)
        ->and($result->snapshot !== null)->toBe($disclosed)
        ->and(publicRecoveryStoredRows())->toBe($before);
    if ($case === 'missing allowance') {
        expect($result->allowanceConsumed)->toBeNull();
    }
    Http::assertSentCount(1);
})->with([
    'message authorization' => ['not authorized', 'authorization_denied', false],
    'missing allowance' => ['missing allowance', 'recovery_allowance_missing', true],
    'wrong owning service' => ['wrong service', 'wrong_service', false],
    'missing message' => ['missing message', 'message_not_found', false],
    'investigation marker' => ['investigation', 'reliable_callback_investigation_required', true],
    'unsupported runtime' => ['runtime', 'unsupported_runtime_configuration', true],
]);

test('public recovery inspects without writes and completes transport exactly once using the original identity', function (): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = publicRecoveryFailedTransport();
    $authority = publicRecoveryAuthority($message);
    $request = publicRecoveryRequest($message);
    $service = app(TalktoRecoveryContract::class);
    $before = publicRecoveryStoredRows();
    $history = $message->attempts()->sole()->getRawOriginal();
    $identity = TalktoRecoveryIdentity::fromMessage($message);
    $jobs = 0;
    Queue::before(function () use (&$jobs): void {
        $jobs++;
    });

    $inspection = $service->inspect($request);
    expect($inspection->isEligible())->toBeTrue()
        ->and($inspection->toArray())->toMatchArray([
            'operation' => 'inspect',
            'status' => 'eligible',
            'eligible' => true,
            'reason' => null,
            'category' => 'outgoing_transport',
            'action' => 'redeliver_original',
            'allowance_consumed' => false,
        ])
        ->and($inspection->snapshot)->toMatchArray(['direction' => 'outgoing', 'overall_status' => 'failed_final'])
        ->and($authority->row($message)->new_status)->toBe('unused')
        ->and(publicRecoveryStoredRows())->toBe($before)
        ->and($jobs)->toBe(0);
    Http::assertSentCount(1);

    $result = $service->recover($request);
    expect($result->isCompleted())->toBeTrue()
        ->and($result->isEligible())->toBeFalse()
        ->and($result->toArray())->toMatchArray([
            'operation' => 'recover',
            'status' => 'completed',
            'eligible' => null,
            'reason' => 'transport_completed',
            'allowance_consumed' => true,
            'transport_outcome' => 'transport_completed',
            'destination_outcome' => null,
            'http_status' => null,
            'transport_response_received' => null,
        ])
        ->and($result->snapshot)->toBe($inspection->snapshot)
        ->and($message->refresh()->overall_status)->toBe('destination_received')
        ->and(TalktoRecoveryIdentity::fromMessage($message)->fingerprint)->toBe($identity->fingerprint)
        ->and($message->attempts()->orderBy('attempt_no')->firstOrFail()->getRawOriginal())->toBe($history)
        ->and($message->attempts()->orderBy('attempt_no')->pluck('status')->all())->toBe(['failed_final', 'sent'])
        ->and($message->retry_count)->toBe(0)
        ->and(TalktoDeadLetter::query()->count())->toBe(0)
        ->and($jobs)->toBe(1);

    foreach ([$request, publicRecoveryRequest($message)] as $duplicate) {
        expect($service->inspect($duplicate)->reason)->toBe('recovery_allowance_consumed')
            ->and($service->recover($duplicate)->reason)->toBe('recovery_allowance_consumed');
    }
    expect($message->attempts()->count())->toBe(2)
        ->and($authority->row($message)->new_status)->toBe('consumed');
    Http::assertSentCount(2);
});

test('execution revalidates authority and each safety decision after eligible inspection', function (string $restriction, string $reason): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = publicRecoveryFailedTransport();
    $authority = publicRecoveryAuthority($message);
    $request = publicRecoveryRequest($message);
    $service = app(TalktoRecoveryContract::class);
    expect($service->inspect($request)->isEligible())->toBeTrue();

    match ($restriction) {
        'transaction authorization' => $authority->rejectInTransaction = true,
        'business safety' => $authority->safeDelivery = false,
        'worker safety' => $authority->workersStopped = false,
        'updated state' => $message->forceFill(['overall_status' => 'completed'])->save(),
    };

    $result = $service->recover($request);
    expect($result->isDenied())->toBeTrue()
        ->and($result->reason)->toBe($reason)
        ->and($authority->row($message)->new_status)->toBe('unused')
        ->and($message->attempts()->count())->toBe(1);
    Http::assertSentCount(1);
})->with([
    ['transaction authorization', 'authorization_denied'],
    ['business safety', 'business_outcome_uncertain'],
    ['worker safety', 'unsafe_worker_ownership'],
    ['updated state', 'terminal_success'],
]);

test('the public API recovers the original incoming handler and distinguishes its actual outcome', function (string $original, string $outcome, string $status, string $reason, string $destinationStatus): void {
    publicRecoveryEnableReliableCallbacks();
    Http::fake();
    PublicRecoveryInventoryHandler::$outcome = $original;
    $message = publicRecoveryIncoming();
    (new ProcessIncomingTalktoMessage($message->id))->handle();
    $message->refresh();

    $attempt = $message->attempts()->sole();
    $history = $attempt->getRawOriginal();
    $identity = TalktoRecoveryIdentity::fromMessage($message);
    $authority = publicRecoveryAuthority($message);
    $request = publicRecoveryRequest($message, reason: 'handler_safety_verified');
    $service = app(TalktoRecoveryContract::class);

    if ($original === 'exception') {
        expect($attempt->error_class)->toBe(QueryException::class)
            ->and($attempt->meta)->not->toHaveKey('result_meta')
            ->and($service->inspect($request)->reason)->toBe('business_outcome_uncertain');
        $authority->recordHandlerException($message, $attempt);
    }
    expect($message->overall_status)->toBe('failed_final')
        ->and($service->inspect($request)->isEligible())->toBeTrue()
        ->and(PublicRecoveryInventoryHandler::$calls)->toBe(1);

    PublicRecoveryInventoryHandler::$outcome = $outcome;
    $result = $service->recover($request);
    expect($result->toArray())->toMatchArray([
        'status' => $status,
        'reason' => $reason,
        'category' => 'incoming_handler',
        'transport_outcome' => null,
        'destination_outcome' => $reason,
        'destination_status' => $destinationStatus,
        'allowance_consumed' => true,
        'transport_response_received' => null,
    ])
        ->and($result->isCompleted())->toBe($status === 'completed')
        ->and($result->snapshot['overall_status'])->toBe('failed_final')
        ->and(PublicRecoveryInventoryHandler::$calls)->toBe(2)
        ->and($message->refresh()->overall_status)->toBe($destinationStatus)
        ->and(TalktoRecoveryIdentity::fromMessage($message)->fingerprint)->toBe($identity->fingerprint)
        ->and($message->attempts()->orderBy('attempt_no')->firstOrFail()->getRawOriginal())->toBe($history)
        ->and($message->attempts()->count())->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(2)
        ->and($service->recover($request)->reason)->toBe('recovery_allowance_consumed')
        ->and(PublicRecoveryInventoryHandler::$calls)->toBe(2);
    Http::assertNothingSent();
})->with([
    'explicit prior failure' => ['failed', 'succeeded', 'completed', 'handler_completed', 'succeeded'],
    'witnessed prior exception' => ['exception', 'succeeded', 'completed', 'handler_completed', 'succeeded'],
    'skipped handler' => ['failed', 'skipped', 'completed', 'handler_skipped', 'skipped'],
    'known handler failure' => ['failed', 'failed', 'failed', 'handler_failed', 'failed_final'],
]);

test('the public API recovers the original failed callback delivery without rerunning the incoming handler', function (): void {
    config(['talkto.callbacks.auto_dispatch' => false]);
    PublicRecoveryInventoryHandler::$outcome = 'succeeded';
    $parent = publicRecoveryIncoming();
    (new ProcessIncomingTalktoMessage($parent->id))->handle();
    $parent->refresh();
    $callback = app(TalktoResultCallbackMessageFactory::class)
        ->createForIncomingResult($parent, TalktoIncomingCommandResult::succeeded());
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['accepted' => true, 'status' => 'applied'])]);
    (new SendTalktoMessage($callback->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));
    $callback->refresh();

    $parentAttempt = $parent->attempts()->sole()->getRawOriginal();
    $identity = TalktoRecoveryIdentity::fromMessage($callback);
    publicRecoveryAuthority($callback);
    $request = publicRecoveryRequest($callback, reason: 'callback_delivery_reconciled');
    $service = app(TalktoRecoveryContract::class);
    expect($service->inspect($request)->toArray())->toMatchArray(['category' => 'callback_delivery', 'action' => 'redeliver_callback']);

    $result = $service->recover($request);
    expect($result->isCompleted())->toBeTrue()
        ->and($result->transportOutcome)->toBe('transport_completed')
        ->and($result->destinationOutcome)->toBeNull()
        ->and($callback->refresh()->overall_status)->toBe('completed')
        ->and(TalktoRecoveryIdentity::fromMessage($callback)->fingerprint)->toBe($identity->fingerprint)
        ->and($parent->attempts()->sole()->getRawOriginal())->toBe($parentAttempt)
        ->and(PublicRecoveryInventoryHandler::$calls)->toBe(1);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://peer.invalid/api/talkto/callback'
        && $request['message_id'] === $callback->message_id && $request['parent_message_id'] === $parent->message_id);
});

test('public results separate authenticated destination evidence from controlled transport evidence', function (bool $succeeded): void {
    $message = null;
    Http::fake(function () use (&$message, $succeeded) {
        if ($message === null) {
            return Http::response('Unavailable.', 503);
        }

        $reported = $succeeded ? TalktoIncomingCommandResult::succeeded() : TalktoIncomingCommandResult::failedFinal('Previous destination attempt failed.');
        expect(publicRecoverySignedCallback($message, $reported))->toMatchArray(['accepted' => true, 'status' => 'applied']);

        return Http::response(['received' => true], 202);
    });

    $message = publicRecoveryFailedTransport();
    $authority = publicRecoveryAuthority($message);
    $service = app(TalktoRecoveryContract::class);
    $request = publicRecoveryRequest($message);
    $result = $service->recover($request);

    expect($result->isCompleted())->toBe($succeeded)
        ->and($result->requiresInvestigation())->toBe(! $succeeded)
        ->and($result->toArray())->toMatchArray([
            'status' => $succeeded ? 'completed' : 'investigation_required',
            'reason' => $succeeded ? 'destination_result_confirmed' : 'destination_outcome_unknown',
            'destination_outcome' => $succeeded ? 'destination_result_confirmed' : 'destination_failure_reported',
            'destination_status' => $succeeded ? 'succeeded' : 'failed_final',
            'http_status' => 202,
            'transport_response_received' => true,
            'allowance_consumed' => true,
        ])
        ->and($message->refresh()->locked_by === null)->toBe($succeeded)
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($service->recover($request)->reason)->toBe('recovery_allowance_consumed');
    if (! $succeeded) {
        expect($result->transportOutcome)->toBe('transport_completed');
    }
    Http::assertSentCount(2);
})->with(['verified destination success' => [true], 'reported destination failure' => [false]]);

test('a verified dispatch failure still reports that the one-time allowance was consumed', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = publicRecoveryFailedTransport();
    $authority = publicRecoveryAuthority($message);
    TalktoDispatchTestHooks::set('dispatch.before_queue', static fn () => throw new RuntimeException('private test dispatch detail'));
    $request = publicRecoveryRequest($message);
    $service = app(TalktoRecoveryContract::class);
    $result = $service->recover($request);
    expect($result->toArray())->toMatchArray([
        'status' => 'dispatch_failed',
        'reason' => 'not_published',
        'allowance_consumed' => true,
        'transport_response_received' => null,
    ])
        ->and($result->isCompleted())->toBeFalse()
        ->and($result->requiresInvestigation())->toBeFalse()
        ->and(json_encode($result->toArray(), JSON_THROW_ON_ERROR))->not->toContain('private test dispatch detail')
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($message->attempts()->count())->toBe(1);
    Http::assertSentCount(1);
});

test('the result projection is deterministic and retains only known typed recovery evidence', function (): void {
    $private = 'private-value-from-engine';
    $engine = [
        'status' => 'investigation_required',
        'reason' => 'delivery_outcome_unknown',
        'message_exists' => true,
        'authority_permitted' => true,
        'direction' => 'outgoing',
        'overall_status' => 'failed_final',
        'transport_status' => $private,
        'category' => 'outgoing_transport',
        'action' => 'redeliver_original',
        'allowance' => ['exists' => true, 'consumed' => true, 'record' => $private],
        'transport_response_received' => false,
        'payload' => [$private],
        'operator_id' => $private,
        'exception' => new RuntimeException($private),
        'runtime_fingerprint' => $private,
        'callback_message_id' => $private,
        'http_status' => (string) $private,
    ];

    $result = TalktoRecoveryResultData::fromEngineResult('recover', $engine);
    $array = $result->toArray();
    expect($array)->toBe(TalktoRecoveryResultData::fromEngineResult('recover', array_reverse($engine, true))->toArray())
        ->and($array)->toMatchArray([
            'operation' => 'recover',
            'status' => 'investigation_required',
            'reason' => 'delivery_outcome_unknown',
            'eligible' => null,
            'allowance_consumed' => true,
            'http_status' => null,
            'transport_response_received' => false,
        ])
        ->and($result->snapshot['overall_status'])->toBe('failed_final')
        ->and($result->snapshot['transport_status'])->toBeNull()
        ->and(json_encode($array, JSON_THROW_ON_ERROR))->not->toContain($private, 'runtime_fingerprint', 'payload', 'operator_id', 'exception');
});

test('unrecognized or malformed recovery outcomes fail closed', function (string $operation, array $engine, string $status): void {
    $result = TalktoRecoveryResultData::fromEngineResult($operation, $engine);
    expect($result->status)->toBe($status)
        ->and($result->reason)->toBe('unrecognized_recovery_result')
        ->and($result->isCompleted())->toBeFalse()
        ->and($result->isEligible())->toBeFalse()
        ->and($result->requiresInvestigation())->toBe($operation === 'recover')
        ->and($result->snapshot)->toBeNull()
        ->and($result->allowanceConsumed)->toBeNull();
})->with([
    'unknown inspection status' => ['inspect', ['status' => 'possible'], 'denied'],
    'unknown execution status' => ['recover', ['status' => 'possible'], 'investigation_required'],
    'completion without proof' => ['recover', ['status' => 'completed', 'reason' => 'transport_completed'], 'investigation_required'],
]);

function publicRecoveryFailedTransport(): TalktoMessage
{
    $message = app(TalktoOutgoingMessageFactory::class)->create('peer', 'inventory.confirm', ['sku' => 'synthetic-sensitive-fixture-value'], [
        'message_id' => 'controlled-public-outgoing',
        'correlation_id' => 'public-recovery-correlation',
        'max_attempts' => 1,
    ]);
    (new SendTalktoMessage($message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));

    return $message->refresh();
}

function publicRecoveryAuthority(?TalktoMessage $message = null): RecoveryAuthorityFixture
{
    $authority = RecoveryAuthorityFixture::install();
    if ($message !== null) {
        $authority->seed($message);
    }
    app()->instance(TalktoRecoveryAuthority::class, $authority);

    return $authority;
}

function publicRecoveryRequest(TalktoMessage|string $message, string $reason = 'peer_delivery_reconciled'): TalktoRecoveryRequest
{
    return new TalktoRecoveryRequest(
        $message instanceof TalktoMessage ? $message->message_id : $message,
        $message instanceof TalktoMessage ? $message->direction : 'outgoing',
        'recovery-operator',
        'service',
        $reason,
        (string) Str::uuid(),
    );
}

function publicRecoveryStoredRows(): array
{
    return collect(['talkto_messages', 'talkto_events', 'talkto_attempts', 'talkto_dead_letters', RecoveryAuthorityFixture::TABLE])
        ->filter(fn (string $table): bool => Schema::hasTable($table))
        ->mapWithKeys(fn (string $table): array => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ])->all();
}

function publicRecoveryEnableReliableCallbacks(): void
{
    config([
        'queue.default' => 'database',
        'queue.connections.database' => [
            'driver' => 'database', 'connection' => 'sqlite', 'table' => 'jobs',
            'queue' => 'public-recovery', 'retry_after' => 90, 'after_commit' => false,
        ],
        'talkto.callbacks.reliable.enabled' => true,
        'talkto.dispatch_intents.enabled' => true,
        'talkto.dispatch_intents.publish_after_commit' => true,
        'talkto.retry.incoming_enabled' => true,
        'talkto.recovery.queue_connection' => 'sync',
    ]);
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
}

function publicRecoveryIncoming(): TalktoMessage
{
    $payload = ['sku' => 'fixture-item'];

    return TalktoMessage::query()->create([
        'message_id' => 'controlled-public-incoming',
        'correlation_id' => 'public-incoming-correlation',
        'direction' => 'incoming',
        'source_service' => 'peer',
        'target_service' => 'testing',
        'command' => 'inventory.confirm',
        'business_key' => 'fixture-work-order',
        'idempotency_key' => 'public-incoming-identity',
        'payload' => $payload,
        'payload_hash' => app(TalktoPayloadHasher::class)->hash($payload),
        'destination_receive_status' => 'received',
        'destination_action_status' => 'queued',
        'overall_status' => 'queued',
        'max_attempts' => 1,
    ]);
}

function publicRecoverySignedCallback(TalktoMessage $message, IncomingCommandResultContract $result): array
{
    config(['talkto.service' => 'peer']);
    try {
        $builder = app(TalktoResultCallbackEnvelopeBuilder::class);
        $envelope = $builder->buildEnvelope(new TalktoMessage([
            'message_id' => $message->message_id,
            'source_service' => 'testing',
            'target_service' => 'peer',
            'command' => $message->command,
            'correlation_id' => $message->correlation_id,
        ]), $result);
        $headers = $builder->buildHeaders($envelope);
    } finally {
        config(['talkto.service' => 'testing']);
    }

    return app(ResultCallbackReceiverContract::class)->receiveResult($envelope, $headers);
}

final class PublicRecoveryInventoryHandler implements TalktoIncomingCommandHandler
{
    public static int $calls = 0;

    public static string $outcome = 'failed';

    public function handle(TalktoMessage $message): IncomingCommandResultContract
    {
        self::$calls++;
        if (self::$outcome === 'exception') {
            DB::select('select unavailable_inventory_column from jobs');
        }

        return match (self::$outcome) {
            'succeeded' => TalktoIncomingCommandResult::succeeded(['confirmed' => true]),
            'skipped' => TalktoIncomingCommandResult::skipped('No inventory update was required.'),
            default => TalktoIncomingCommandResult::failedFinal('The inventory update was not available.'),
        };
    }
}
