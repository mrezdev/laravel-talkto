<?php

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\QueueRoutes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoMessageRecoveryService;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchTestHooks;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;

beforeEach(function (): void {
    config([
        'queue.connections.sync' => ['driver' => 'sync'],
        'queue.connections.controlled-sync' => ['driver' => 'sync', 'after_commit' => true],
        'talkto.retry.max_attempts' => 1,
        'talkto.outgoing.peer' => ['url' => 'https://peer.invalid', 'secret' => 'recovery-queue-fixture'],
    ]);

    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    expect($this->artisan('migrate')->run())->toBe(0);
});

afterEach(function (): void {
    TalktoDispatchTestHooks::reset();
});

test('controlled recovery uses a dedicated native sync queue and preserves ordinary database dispatch', function (): void {
    $this->loadLaravelMigrations();
    config([
        'queue.default' => 'database',
        'queue.connections.database' => ['driver' => 'database', 'connection' => 'sqlite', 'table' => 'jobs', 'queue' => 'application', 'retry_after' => 90, 'after_commit' => false],
        'talkto.recovery.queue_connection' => 'controlled-sync',
    ]);
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    [$message, $request, $authority] = recoveryQueueRequest();

    $ordinaryQueue = 'application';
    if (app()->bound('queue.routes') && app('queue.routes') instanceof QueueRoutes) {
        $ordinaryQueue = 'application-outgoing';
        app('queue.routes')->set(SendTalktoMessage::class, $ordinaryQueue, 'database');
    }

    $ordinary = app(TalktoOutgoingMessageFactory::class)->create('peer', 'catalog.refresh', ['fixture' => 'ordinary']);
    SendTalktoMessage::dispatch($ordinary->id);
    expect(DB::table('jobs')->sole()->queue)->toBe($ordinaryQueue);

    $boundaries = [];
    Queue::before(function (JobProcessing $event) use (&$boundaries, $message, $authority): void {
        $boundaries[] = [
            $event->connectionName,
            config('queue.default'),
            DB::connection()->transactionLevel(),
            $authority->row($message)->new_status,
        ];
    });

    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['status' => 'completed', 'reason' => 'transport_completed'])
        ->and($boundaries)->toBe([['controlled-sync', 'database', 0, 'consumed']])
        ->and(config('queue.default'))->toBe('database')
        ->and(DB::table('jobs')->sole()->queue)->toBe($ordinaryQueue)
        ->and($ordinary->fresh()->overall_status)->toBe('waiting_to_send')
        ->and($message->fresh()->overall_status)->toBe('destination_received')
        ->and($message->attempts()->count())->toBe(2);
    Http::assertSentCount(2);
});

test('controlled recovery can discover native sync when the ordinary queue is configured for Redis', function (): void {
    config([
        'queue.default' => 'redis',
        'queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'application', 'retry_after' => 90],
    ]);
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    [$message, $request] = recoveryQueueRequest();
    $connections = [];
    Queue::before(function (JobProcessing $event) use (&$connections): void {
        $connections[] = $event->connectionName;
    });

    expect(app(TalktoMessageRecoveryService::class)->recover($request)['status'])->toBe('completed')
        ->and($connections)->toBe(['sync'])
        ->and(config('queue.default'))->toBe('redis')
        ->and($message->fresh()->overall_status)->toBe('destination_received');
    Http::assertSentCount(2);
});

test('recovery denied by a missing or unsupported sync route leaves the allowance untouched', function (?string $requested): void {
    config([
        'queue.default' => 'database',
        'talkto.recovery.queue_connection' => $requested,
        'queue.connections' => $requested === null
            ? ['database' => ['driver' => 'database']]
            : ['database' => ['driver' => 'database'], 'sync' => ['driver' => 'sync']],
    ]);
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    [$message, $request, $authority] = recoveryQueueRequest();
    $service = app(TalktoMessageRecoveryService::class);
    $denial = ['eligible' => false, 'reason' => 'unsupported_runtime_configuration', 'action' => 'configure_native_sync_recovery_connection'];

    expect($service->inspect($request))->toMatchArray($denial)
        ->and($service->recover($request))->toMatchArray($denial)
        ->and($authority->row($message)->new_status)->toBe('unused')
        ->and($message->fresh()->locked_by)->toBeNull()
        ->and($message->attempts()->count())->toBe(1);
    Http::assertSentCount(1);
})->with([
    'no configured sync connection' => [null],
    'explicitly selected missing connection' => ['not-configured'],
    'explicitly selected asynchronous driver' => ['database'],
]);

test('recovery rejects an already resolved queue whose configuration now claims to be synchronous', function (): void {
    config([
        'queue.connections.controlled-sync' => ['driver' => 'null'],
        'talkto.recovery.queue_connection' => 'controlled-sync',
    ]);
    Queue::connection('controlled-sync');
    config(['queue.connections.controlled-sync.driver' => 'sync']);
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    [$message, $request, $authority] = recoveryQueueRequest();

    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['eligible' => false, 'action' => 'configure_native_sync_recovery_connection'])
        ->and($authority->row($message)->new_status)->toBe('unused')
        ->and($message->attempts()->count())->toBe(1);
    Http::assertSentCount(1);
});

test('switching the approved recovery connection after commit rejects dispatch without refunding', function (): void {
    config(['talkto.recovery.queue_connection' => 'controlled-sync']);
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    [$message, $request, $authority] = recoveryQueueRequest();
    TalktoDispatchTestHooks::set('dispatch.before_queue', fn () => config(['talkto.recovery.queue_connection' => 'sync']));

    expect(app(TalktoMessageRecoveryService::class)->recover($request))
        ->toMatchArray(['status' => 'dispatch_failed', 'reason' => 'not_published'])
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($message->fresh()->locked_by)->toBeNull()
        ->and($message->attempts()->count())->toBe(1);
    Http::assertSentCount(1);
});

test('the recovery worker rechecks the selected sync connection before transport', function (): void {
    config(['talkto.recovery.queue_connection' => 'controlled-sync']);
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    [$message, $request, $authority] = recoveryQueueRequest();
    Queue::before(fn () => config(['queue.connections.controlled-sync.driver' => 'database']));

    expect(app(TalktoMessageRecoveryService::class)->recover($request)['status'])->toBe('investigation_required')
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($message->fresh()->locked_by)->toStartWith('dispatch-claim:controlled-recovery:')
        ->and($message->attempts()->count())->toBe(1);
    Http::assertSentCount(1);
});

/** @return array{TalktoMessage, TalktoRecoveryRequest, RecoveryAuthorityFixture} */
function recoveryQueueRequest(): array
{
    $message = app(TalktoOutgoingMessageFactory::class)->create('peer', 'catalog.refresh', ['fixture' => 'recovery']);
    (new SendTalktoMessage($message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));
    $message->refresh();
    expect($message->overall_status)->toBe('failed_final');
    $authority = RecoveryAuthorityFixture::install();
    $authority->seed($message);
    app()->instance(TalktoRecoveryAuthority::class, $authority);
    $request = new TalktoRecoveryRequest($message->message_id, 'outgoing', 'recovery-operator', 'service', 'peer_delivery_reconciled', (string) Str::uuid());

    return [$message, $request, $authority];
}
