<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\IncomingCommandResultContract;
use Mrezdev\LaravelTalkto\Contracts\ResultCallbackReceiverContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoDeadLetter;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory;
use Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackMessageFactory;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;

beforeEach(function (): void {
    putenv('TALKTO_PANEL_ENABLED=true');
    $_ENV['TALKTO_PANEL_ENABLED'] = $_SERVER['TALKTO_PANEL_ENABLED'] = 'true';
    $this->refreshApplication();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    expect($this->artisan('migrate')->run())->toBe(0);

    config([
        'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'talkto.panel.actions.recovery_enabled' => true,
        'talkto.retry.max_attempts' => 1,
        'talkto.dead_letter.enabled' => false,
        'talkto.outgoing.peer' => [
            'url' => 'https://peer.invalid',
            'secret' => 'panel-synthetic-key',
            'endpoint' => '/api/talkto/receive',
            'callback_endpoint' => '/api/talkto/callback',
        ],
        'talkto.incoming.peer' => ['secret' => 'panel-synthetic-key', 'allowed_commands' => ['inventory.confirm', 'talkto.result']],
        'talkto.outgoing.testing' => ['url' => 'https://testing.invalid', 'secret' => 'panel-synthetic-key'],
        'talkto.incoming.handlers' => ['inventory.confirm' => PanelRecoveryInventoryHandler::class],
        'queue.default' => 'sync',
    ]);
    $this->actingAs(new GenericUser(['id' => 'panel-ops-42']));
    Gate::define('viewTalktoPanel', fn (GenericUser $user): bool => $user->getAuthIdentifier() === 'panel-ops-42');
    Gate::define('recoverTalktoMessage', fn (GenericUser $user, string $id, string $direction): bool => $user->getAuthIdentifier() === 'panel-ops-42'
        && str_starts_with($id, 'panel-recovery-') && in_array($direction, ['incoming', 'outgoing'], true));
    $this->withSession(['_token' => 'panel-fixture-csrf'])->withCookie(config('session.cookie'), session()->getId())
        ->withCredentials()->withHeader('X-CSRF-TOKEN', 'panel-fixture-csrf');
    Http::preventStrayRequests();
    PanelRecoveryInventoryHandler::$calls = 0;
    PanelRecoveryInventoryHandler::$outcome = 'failed';
});

afterEach(function (): void {
    putenv('TALKTO_PANEL_ENABLED');
    unset($_ENV['TALKTO_PANEL_ENABLED'], $_SERVER['TALKTO_PANEL_ENABLED']);
});

test('panel inspection preserves all original rows and execution settles one real outgoing transport', function (): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true], 202)]);
    $message = panelRecoveryFailedTransport();
    $authority = panelRecoveryEnroll($message);
    $before = panelRecoveryLedger();
    $fingerprint = TalktoRecoveryIdentity::fromMessage($message)->fingerprint;
    $attempt = $message->attempts()->sole()->getRawOriginal();
    $uuid = (string) Str::uuid();

    $inspection = $this->postJson(panelRecoveryEndpoint($message, 'inspect'), panelRecoveryInput($message, $uuid))
        ->assertOk()
        ->assertJsonPath('result.status', 'eligible')
        ->assertJsonPath('result.category', 'outgoing_transport')
        ->assertJsonPath('result.allowance_consumed', false)
        ->assertJsonPath('result.snapshot.overall_status', 'failed_final');
    $confirmation = $inspection->json('confirmation');
    expect($confirmation)->toBeString()->not->toContain($uuid, 'peer_delivery_reconciled');
    expect(panelRecoveryLedger())->toBe($before);
    Http::assertSentCount(1);

    $payload = ['direction' => 'outgoing', 'confirmation' => $confirmation];
    $this->postJson(panelRecoveryEndpoint($message, 'execute'), $payload)
        ->assertOk()
        ->assertJsonPath('result.status', 'completed')
        ->assertJsonPath('result.reason', 'transport_completed')
        ->assertJsonPath('result.destination_outcome', null)
        ->assertJsonPath('result.allowance_consumed', true)
        ->assertJsonPath('result.snapshot.overall_status', 'failed_final')
        ->assertJsonPath('confirmation', null)
        ->assertDontSee($uuid)
        ->assertDontSee('panel-ops-42')
        ->assertDontSee($fingerprint);

    expect($message->attempts()->count())->toBe(2)
        ->and($message->attempts()->orderBy('id')->firstOrFail()->getRawOriginal())->toBe($attempt)
        ->and(TalktoRecoveryIdentity::fromMessage($message->refresh())->fingerprint)->toBe($fingerprint)
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and(TalktoDeadLetter::query()->where('message_id', $message->message_id)->count())->toBe(0);
    $this->postJson(panelRecoveryEndpoint($message, 'execute'), $payload)
        ->assertUnprocessable()->assertJsonPath('result.reason', 'recovery_allowance_consumed');
    $this->postJson(panelRecoveryEndpoint($message, 'inspect'), panelRecoveryInput($message, (string) Str::uuid()))
        ->assertUnprocessable()->assertJsonPath('result.reason', 'recovery_allowance_consumed')->assertJsonPath('confirmation', null);
    expect($message->attempts()->count())->toBe(2);
    Http::assertSentCount(2);
});

test('the confirmation preserves engine revalidation and never reopens a protected delivery', function (string $scenario, int $status, string $reason): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->pushStatus(503)]);
    $message = panelRecoveryFailedTransport();
    $authority = panelRecoveryEnroll($message);
    $inspection = $this->postJson(panelRecoveryEndpoint($message, 'inspect'), panelRecoveryInput($message, (string) Str::uuid()))->assertOk();
    $payload = ['direction' => 'outgoing', 'confirmation' => $inspection->json('confirmation')];

    if ($scenario === 'message changed') {
        $message->forceFill(['overall_status' => 'completed', 'destination_action_status' => 'succeeded', 'completed_at' => now()])->save();
    } elseif ($scenario === 'worker fence lost') {
        $authority->workersStopped = false;
    }

    $response = $this->postJson(panelRecoveryEndpoint($message, 'execute'), $payload)
        ->assertStatus($status)
        ->assertJsonPath('result.reason', $reason)
        ->assertJsonPath('confirmation', null);

    if ($scenario === 'uncertain delivery') {
        $response->assertJsonPath('result.status', 'investigation_required')->assertJsonPath('result.http_status', 503)
            ->assertJsonPath('result.allowance_consumed', true);
        expect($message->refresh()->locked_by)->toStartWith('dispatch-claim:controlled-recovery:')
            ->and($message->attempts()->count())->toBe(2)
            ->and($authority->row($message)->new_status)->toBe('consumed');
        $this->postJson(panelRecoveryEndpoint($message, 'execute'), $payload)->assertUnprocessable()
            ->assertJsonPath('result.reason', 'recovery_allowance_consumed');
        Http::assertSentCount(2);
    } else {
        expect($message->attempts()->count())->toBe(1)->and($authority->row($message)->new_status)->toBe('unused');
        Http::assertSentCount(1);
    }
})->with([
    'changed message' => ['message changed', 422, 'terminal_success'],
    'revoked worker safety' => ['worker fence lost', 422, 'unsafe_worker_ownership'],
    'uncertain delivery' => ['uncertain delivery', 409, 'delivery_outcome_unknown'],
]);

test('the panel executes a genuine reliable handler once and persists a callback through the normal queue', function (string $priorFailure): void {
    panelRecoveryReliableQueue();
    Http::fake();
    PanelRecoveryInventoryHandler::$outcome = $priorFailure;
    $message = panelRecoveryIncoming();
    (new ProcessIncomingTalktoMessage($message->id))->handle();
    $message->refresh();
    $identity = TalktoRecoveryIdentity::fromMessage($message);
    $attempt = $message->attempts()->sole();
    $historical = $attempt->getRawOriginal();
    $authority = panelRecoveryEnroll($message);
    $uuid = (string) Str::uuid();
    $input = panelRecoveryInput($message, $uuid, 'handler_safety_verified');
    expect($message->overall_status)->toBe('failed_final')->and(DB::table('jobs')->count())->toBe(1);

    if ($priorFailure === 'exception') {
        expect($attempt->error_class)->toBe(QueryException::class);
        $this->postJson(panelRecoveryEndpoint($message, 'inspect'), $input)->assertUnprocessable()
            ->assertJsonPath('result.reason', 'business_outcome_uncertain')->assertJsonPath('confirmation', null);
        $authority->recordHandlerException($message, $attempt);
    }

    $before = panelRecoveryLedger();
    $inspection = $this->postJson(panelRecoveryEndpoint($message, 'inspect'), $input)
        ->assertOk()->assertJsonPath('result.category', 'incoming_handler');
    expect(panelRecoveryLedger())->toBe($before)->and(PanelRecoveryInventoryHandler::$calls)->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);

    PanelRecoveryInventoryHandler::$outcome = 'succeeded';
    $payload = ['direction' => 'incoming', 'confirmation' => $inspection->json('confirmation')];
    $this->postJson(panelRecoveryEndpoint($message, 'execute'), $payload)
        ->assertOk()->assertJsonPath('result.reason', 'handler_completed')
        ->assertJsonPath('result.transport_outcome', null)->assertJsonPath('result.destination_status', 'succeeded');

    $callback = TalktoMessage::query()->where('parent_message_id', $message->message_id)->latest('id')->firstOrFail();
    expect($message->refresh()->overall_status)->toBe('succeeded')
        ->and($message->attempts()->count())->toBe(2)
        ->and($attempt->refresh()->getRawOriginal())->toBe($historical)
        ->and(TalktoRecoveryIdentity::fromMessage($message)->fingerprint)->toBe($identity->fingerprint)
        ->and($callback->payload)->toMatchArray(['status' => 'succeeded', 'result' => ['confirmed' => true]])
        ->and(DB::table('jobs')->count())->toBe(2);
    $this->postJson(panelRecoveryEndpoint($message, 'execute'), $payload)->assertUnprocessable()
        ->assertJsonPath('result.reason', 'recovery_allowance_consumed');
    expect(PanelRecoveryInventoryHandler::$calls)->toBe(2);
    Http::assertNothingSent();
})->with(['a returned failure' => ['failed'], 'a witnessed exception' => ['exception']]);

test('panel recovery retries the original result callback and does not rerun its handler', function (): void {
    config(['talkto.callbacks.auto_dispatch' => false]);
    PanelRecoveryInventoryHandler::$outcome = 'succeeded';
    $incoming = panelRecoveryIncoming();
    (new ProcessIncomingTalktoMessage($incoming->id))->handle();
    $callback = app(TalktoResultCallbackMessageFactory::class)->createForIncomingResult(
        $incoming->refresh(), TalktoIncomingCommandResult::succeeded(['confirmed' => true]),
        ['callback_message_id' => 'panel-recovery-result-callback'],
    );
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['accepted' => true, 'status' => 'applied'])]);
    (new SendTalktoMessage($callback->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));
    $callback->refresh();
    $identity = TalktoRecoveryIdentity::fromMessage($callback);
    panelRecoveryEnroll($callback);

    $inspection = $this->postJson(panelRecoveryEndpoint($callback, 'inspect'), panelRecoveryInput($callback, (string) Str::uuid(), 'callback_delivery_reconciled'))
        ->assertOk()->assertJsonPath('result.category', 'callback_delivery');
    $this->postJson(panelRecoveryEndpoint($callback, 'execute'), ['direction' => 'outgoing', 'confirmation' => $inspection->json('confirmation')])
        ->assertOk()->assertJsonPath('result.reason', 'transport_completed');

    expect(TalktoRecoveryIdentity::fromMessage($callback->refresh())->fingerprint)->toBe($identity->fingerprint)
        ->and($callback->attempts()->count())->toBe(2)->and(PanelRecoveryInventoryHandler::$calls)->toBe(1);
    Http::assertSentCount(2);
});

test('an early authenticated result reaches the source original while the panel correctly reports destination success', function (): void {
    $original = null;
    Http::fake(function () use (&$original) {
        if ($original === null) {
            return Http::response('Unavailable', 503);
        }

        config(['talkto.service' => 'peer']);
        try {
            $builder = app(TalktoResultCallbackEnvelopeBuilder::class);
            $envelope = $builder->buildEnvelope(new TalktoMessage([
                'message_id' => $original->message_id,
                'source_service' => 'testing',
                'target_service' => 'peer',
                'command' => $original->command,
                'correlation_id' => $original->correlation_id,
            ]), TalktoIncomingCommandResult::succeeded(['confirmed' => true]));
            $headers = $builder->buildHeaders($envelope);
        } finally {
            config(['talkto.service' => 'testing']);
        }

        expect(app(ResultCallbackReceiverContract::class)->receiveResult($envelope, $headers))
            ->toMatchArray(['accepted' => true, 'status' => 'applied']);

        return Http::response(['received' => true], 202);
    });
    $original = panelRecoveryFailedTransport();
    panelRecoveryEnroll($original);
    $inspection = $this->postJson(panelRecoveryEndpoint($original, 'inspect'), panelRecoveryInput($original, (string) Str::uuid()))->assertOk();
    $this->postJson(panelRecoveryEndpoint($original, 'execute'), ['direction' => 'outgoing', 'confirmation' => $inspection->json('confirmation')])
        ->assertOk()->assertJsonPath('result.reason', 'destination_result_confirmed')
        ->assertJsonPath('result.destination_status', 'succeeded')->assertJsonPath('result.http_status', 202);
    expect($original->refresh()->overall_status)->toBe('completed')->and($original->locked_by)->toBeNull();
    Http::assertSentCount(2);
});

function panelRecoveryEndpoint(TalktoMessage $message, string $operation): string
{
    return route('talkto.panel.messages.recovery.'.$operation, ['message' => $message->message_id], false);
}

function panelRecoveryInput(TalktoMessage $message, string $uuid, string $reason = 'peer_delivery_reconciled'): array
{
    return ['direction' => $message->direction, 'request_id' => $uuid, 'reason' => $reason];
}

function panelRecoveryEnroll(TalktoMessage $message): RecoveryAuthorityFixture
{
    $authority = RecoveryAuthorityFixture::install();
    $authority->operatorId = 'panel-ops-42';
    $authority->operatorType = 'user';
    $authority->seed($message);
    app()->instance(TalktoRecoveryAuthority::class, $authority);

    return $authority;
}

function panelRecoveryFailedTransport(): TalktoMessage
{
    $message = app(TalktoOutgoingMessageFactory::class)->create('peer', 'inventory.confirm', ['sku' => 'fixture-only'], [
        'message_id' => 'panel-recovery-outgoing', 'correlation_id' => 'panel-recovery-correlation', 'max_attempts' => 1,
    ]);
    (new SendTalktoMessage($message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));

    return $message->refresh();
}

function panelRecoveryLedger(): array
{
    return collect(['talkto_messages', 'talkto_attempts', 'talkto_events', 'talkto_dead_letters', 'talkto_dispatch_intents', RecoveryAuthorityFixture::TABLE])
        ->filter(fn (string $table): bool => Schema::hasTable($table))
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

function panelRecoveryIncoming(): TalktoMessage
{
    $payload = ['sku' => 'fixture-only'];

    return TalktoMessage::query()->create([
        'message_id' => 'panel-recovery-incoming', 'direction' => 'incoming', 'command' => 'inventory.confirm',
        'correlation_id' => 'panel-recovery-correlation', 'idempotency_key' => 'panel-recovery-key',
        'source_service' => 'peer', 'target_service' => 'testing', 'overall_status' => 'queued',
        'destination_receive_status' => 'received', 'destination_action_status' => 'queued',
        'payload' => $payload, 'payload_hash' => app(TalktoPayloadHasher::class)->hash($payload), 'max_attempts' => 1,
    ]);
}

function panelRecoveryReliableQueue(): void
{
    config([
        'queue.default' => 'database',
        'queue.connections.database' => [
            'driver' => 'database', 'connection' => 'sqlite', 'table' => 'jobs',
            'queue' => 'panel-recovery', 'retry_after' => 90, 'after_commit' => false,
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

final class PanelRecoveryInventoryHandler implements TalktoIncomingCommandHandler
{
    public static int $calls = 0;

    public static string $outcome = 'failed';

    public function handle(TalktoMessage $message): IncomingCommandResultContract
    {
        self::$calls++;
        if (self::$outcome === 'exception') {
            DB::select('select unavailable_inventory_column from jobs');
        }

        return self::$outcome === 'succeeded'
            ? TalktoIncomingCommandResult::succeeded(['confirmed' => true])
            : TalktoIncomingCommandResult::failedFinal('The fixture operation was not available.');
    }
}
