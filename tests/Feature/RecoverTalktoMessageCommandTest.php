<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Contracts\IncomingCommandResultContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoDispatchClaimingService;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory;
use Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchTestHooks;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    config([
        'queue.default' => 'sync',
        'talkto.retry.max_attempts' => 1,
        'talkto.dead_letter.enabled' => false,
        'talkto.outgoing.peer' => ['url' => 'https://peer.invalid', 'secret' => 'synthetic-cli-signing-key'],
    ]);
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    expect(Artisan::call('migrate', ['--no-interaction' => true]))->toBe(0);
});

afterEach(function (): void {
    TalktoDispatchTestHooks::reset();
});

test('the single-message recovery command is registered alongside the existing recovery commands', function (): void {
    $commands = Artisan::all();

    expect($commands)->toHaveKeys([
        'talkto:recover-message', 'talkto:retry-failed', 'talkto:dlq-reprocess',
        'talkto:recover-stale', 'talkto:recover-undispatched', 'talkto:trace',
    ]);
    $definition = $commands['talkto:recover-message']->getDefinition();
    expect($definition->getArgument('message_id')->isRequired())->toBeTrue()
        ->and($definition->hasOption('force'))->toBeFalse()
        ->and($definition->hasOption('all'))->toBeFalse()
        ->and($definition->hasOption('operator-type'))->toBeFalse();
});

test('invalid recovery input returns only a safe validation result without invoking the public API', function (array $changes, string $reason): void {
    $contract = Mockery::mock(TalktoRecoveryContract::class);
    $contract->shouldNotReceive('inspect');
    $contract->shouldNotReceive('recover');
    app()->instance(TalktoRecoveryContract::class, $contract);

    $input = array_replace(recoveryCliInput('message'), $changes);
    $input = array_filter($input, fn (mixed $value): bool => $value !== null);
    [$code, $output] = recoveryCliRun($input);

    expect($code)->toBe(2)
        ->and(recoveryCliJson($output))->toMatchArray(['status' => 'invalid_input', 'reason' => $reason])
        ->and($output)->not->toContain('private@example.invalid', 'secret-option', str_repeat('x', 201));
})->with([
    'missing message' => [['message_id' => null], 'invalid_command_syntax'],
    'missing direction' => [['--direction' => null], 'invalid_recovery_request'],
    'missing operator' => [['--operator' => null], 'invalid_recovery_request'],
    'missing reason' => [['--reason' => null], 'invalid_recovery_request'],
    'missing request ID' => [['--request-id' => null], 'invalid_recovery_request'],
    'malformed message' => [['message_id' => 'two IDs'], 'invalid_recovery_request'],
    'invalid direction' => [['--direction' => 'all'], 'invalid_recovery_request'],
    'invalid operator' => [['--operator' => 'private@example.invalid'], 'invalid_recovery_request'],
    'empty reason' => [['--reason' => ' '], 'invalid_recovery_request'],
    'oversized reason' => [['--reason' => str_repeat('x', 201)], 'invalid_recovery_request'],
    'invalid UUID' => [['--request-id' => 'authorization'], 'invalid_recovery_request'],
    'conflicting flags' => [['--execute' => true, '--dry-run' => true], 'conflicting_execution_options'],
    'unsupported force' => [['--force' => true, '--execute' => true], 'invalid_command_syntax'],
    'unsupported bulk flag' => [['--all' => true, '--execute' => true], 'invalid_command_syntax'],
    'unknown argument' => [['secret-option' => 'secret-option', '--execute' => true], 'invalid_command_syntax'],
    'string execution switch' => [['--execute' => 'false'], 'invalid_command_syntax'],
]);

test('shell syntax errors are rejected as JSON before recovery can run', function (): void {
    $contract = Mockery::mock(TalktoRecoveryContract::class);
    $contract->shouldNotReceive('inspect');
    $contract->shouldNotReceive('recover');
    app()->instance(TalktoRecoveryContract::class, $contract);

    $code = Artisan::call('talkto:recover-message message --force --execute --no-interaction --json');

    expect($code)->toBe(2)->and(recoveryCliJson(Artisan::output()))->toMatchArray([
        'operation' => 'recover', 'status' => 'invalid_input', 'reason' => 'invalid_command_syntax',
    ]);
});

test('inspection is read only even when the handler is eligible for recovery', function (bool $dryRun, bool $json): void {
    Http::fake();
    $message = recoveryCliFailedIncoming();
    $authority = recoveryCliAuthority($message);
    $snapshot = recoveryCliStoredRows();
    $jobsStarted = 0;
    Event::listen(JobProcessing::class, function () use (&$jobsStarted): void {
        $jobsStarted++;
    });

    $input = recoveryCliInput($message->message_id, 'incoming');
    $input['--dry-run'] = $dryRun;
    $input['--json'] = $json;
    [$code, $output] = recoveryCliRun($input);

    expect($code)->toBe(0)
        ->and(recoveryCliStoredRows())->toBe($snapshot)
        ->and($authority->row($message)->new_status)->toBe('unused')
        ->and(RecoveryCliHandler::$calls)->toBe(1)
        ->and($jobsStarted)->toBe(0);
    Http::assertNothingSent();

    if ($json) {
        expect(recoveryCliJson($output))->toMatchArray([
            'operation' => 'inspect',
            'status' => 'eligible',
            'eligible' => true,
            'reason' => null,
            'category' => 'incoming_handler',
            'action' => 'process_original',
            'snapshot' => [
                'direction' => 'incoming', 'overall_status' => 'failed_final', 'transport_status' => null,
                'destination_receive_status' => 'received', 'destination_action_status' => 'failed_final',
            ],
            'allowance_consumed' => false,
            'http_status' => null,
        ]);
    } else {
        expect($output)->toContain(
            'Read-only inspection. No recovery was executed.',
            'Eligible for controlled recovery.',
            'Direction: incoming',
            'Failure category: incoming_handler',
            'Pre-execution message status: failed_final',
            'Process the original incoming message on the destination service.',
            'Use --execute',
        );
    }
})->with([
    'default human inspection' => [false, false],
    'explicit JSON dry-run' => [true, true],
]);

test('explicit execute calls the public recover operation exactly once with the CLI identity type', function (): void {
    $input = recoveryCliInput('public-id', 'incoming');
    $input['--execute'] = true;
    $input['--request-id'] = strtoupper($input['--request-id']);
    $input['--reason'] = '  Approved reason, including its original whitespace.  ';
    $contract = Mockery::mock(TalktoRecoveryContract::class);
    $contract->shouldNotReceive('inspect');
    $contract->shouldReceive('recover')->once()->withArgs(fn (TalktoRecoveryRequest $request): bool => $request->messageId === 'public-id'
        && $request->direction === 'incoming' && $request->operatorType === 'cli'
        && $request->operatorId === $input['--operator'] && $request->reason === $input['--reason']
        && $request->requestId === strtolower($input['--request-id']))
        ->andReturn(TalktoRecoveryResultData::fromEngineResult('recover', ['status' => 'denied', 'reason' => 'authorization_denied']));
    app()->instance(TalktoRecoveryContract::class, $contract);

    [$code, $output] = recoveryCliRun($input);

    expect($code)->toBe(1)
        ->and(recoveryCliJson($output))->toMatchArray(['operation' => 'recover', 'status' => 'denied', 'reason' => 'authorization_denied'])
        ->and($output)->not->toContain($input['--reason'], $input['--operator']);
});

test('ordinary transport recovery executes through an authorized CLI principal without claiming destination success', function (bool $json): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = recoveryCliFailedOutgoing();
    $authority = recoveryCliAuthority($message);
    $originalAttempt = $message->attempts()->sole()->getRawOriginal();
    $input = recoveryCliInput($message->message_id);
    [$code, $output] = recoveryCliRun(array_replace($input, ['--execute' => true, '--json' => $json]));

    expect($code)->toBe(0)
        ->and($message->refresh()->overall_status)->toBe('destination_received')
        ->and($message->attempts()->oldest('id')->firstOrFail()->getRawOriginal())->toBe($originalAttempt)
        ->and($message->attempts()->count())->toBe(2)
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($output)->not->toContain('synthetic-cli-signing-key', 'sensitive-cli-payload', 'Recovery successful');
    if ($json) {
        expect(recoveryCliJson($output))->toMatchArray([
            'operation' => 'recover',
            'status' => 'completed',
            'reason' => 'transport_completed',
            'destination_outcome' => null,
            'snapshot' => [
                'direction' => 'outgoing', 'overall_status' => 'failed_final', 'transport_status' => 'failed_final',
                'destination_receive_status' => null, 'destination_action_status' => null,
            ],
            'http_status' => null,
        ]);
    } else {
        expect($output)->toContain('Transport completed. Destination business success is unconfirmed.');
    }

    foreach ([$input['--request-id'], (string) Str::uuid()] as $authorizationId) {
        [$duplicate, $duplicateOutput] = recoveryCliRun(array_replace($input, ['--execute' => true, '--request-id' => $authorizationId]));

        expect($duplicate)->toBe(1)
            ->and(recoveryCliJson($duplicateOutput))->toMatchArray(['status' => 'denied', 'reason' => 'recovery_allowance_consumed', 'allowance_consumed' => true]);
    }
    Http::assertSentCount(2);
})->with([true, false]);

test('a CLI result distinguishes completed, skipped, and failed handlers and never repeats the original work', function (string $handler, bool $json, int $expectedExit, string $status, string $reason, string $human): void {
    Http::fake();
    $message = recoveryCliFailedIncoming();
    $authority = recoveryCliAuthority($message);
    RecoveryCliHandler::$outcome = $handler;
    $input = recoveryCliInput($message->message_id, 'incoming');
    [$code, $output] = recoveryCliRun(array_replace($input, ['--execute' => true, '--json' => $json]));

    expect($code)->toBe($expectedExit)
        ->and(RecoveryCliHandler::$calls)->toBe(2)
        ->and($message->attempts()->count())->toBe(2)
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and(DB::table('jobs')->count())->toBe(2)
        ->and($output)->not->toContain('private handler detail', 'Recovery successful');
    Http::assertNothingSent();
    if ($json) {
        expect(recoveryCliJson($output))->toMatchArray(['operation' => 'recover', 'status' => $status, 'reason' => $reason]);
    } else {
        expect($output)->toContain($human);
    }

    foreach ([$input['--request-id'], (string) Str::uuid()] as $authorizationId) {
        [$code, $output] = recoveryCliRun(array_replace($input, ['--execute' => true, '--request-id' => $authorizationId]));
        expect($code)->toBe(1)->and(recoveryCliJson($output)['reason'])->toBe('recovery_allowance_consumed');
    }
    expect(RecoveryCliHandler::$calls)->toBe(2);
})->with([
    'completed handler in JSON' => ['succeeded', true, 0, 'completed', 'handler_completed', ''],
    'completed handler in text' => ['succeeded', false, 0, 'completed', 'handler_completed', 'The destination handler completed. Delivery of its result to the source is unconfirmed.'],
    'skipped handler in text' => ['skipped', false, 0, 'completed', 'handler_skipped', 'The destination handler returned a skipped result.'],
    'failed handler in JSON' => ['failed', true, 1, 'failed', 'handler_failed', ''],
    'failed handler in text' => ['failed', false, 1, 'failed', 'handler_failed', 'The destination handler reported a final failure.'],
]);

test('CLI execution cannot bypass host authentication or safety checks', function (string $scenario, string $reason, bool $execute): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryCliFailedOutgoing();
    if ($scenario !== 'no authority') {
        $authority = recoveryCliAuthority($message);
        match ($scenario) {
            'web principal only' => $authority->operatorType = 'user',
            'unverified caller reference' => $authority->operatorId = 'another-operator',
            'no business safety' => $authority->safeDelivery = false,
            'no worker safety' => $authority->workersStopped = false,
        };
    }
    $snapshot = recoveryCliStoredRows();

    [$code, $output] = recoveryCliRun(array_replace(recoveryCliInput($message->message_id), ['--execute' => $execute]));

    expect($code)->toBe(1)
        ->and(recoveryCliJson($output))->toMatchArray(['operation' => $execute ? 'recover' : 'inspect', 'status' => 'denied', 'reason' => $reason])
        ->and(recoveryCliStoredRows())->toBe($snapshot)
        ->and($output)->not->toContain('sensitive-cli-payload', 'synthetic-cli-signing-key', 'recovery-operator');
    Http::assertSentCount(1);
})->with([
    'execution without an authority' => ['no authority', 'authorization_required', true],
    'inspection without an authority' => ['no authority', 'authorization_required', false],
    'an authority for web principals' => ['web principal only', 'authorization_denied', true],
    'an unverified operator argument' => ['unverified caller reference', 'authorization_denied', true],
    'missing business proof' => ['no business safety', 'business_outcome_uncertain', true],
    'missing worker proof' => ['no worker safety', 'unsafe_worker_ownership', true],
]);

test('missing or wildcard ids never expand from the original public message id to a database key or selection', function (string $identifier): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryCliFailedOutgoing();
    $authority = recoveryCliAuthority($message);

    [$code, $output] = recoveryCliRun(array_replace(
        recoveryCliInput($identifier === 'database key' ? (string) $message->getKey() : '*'), ['--execute' => true],
    ));

    expect($code)->toBe(1)
        ->and(recoveryCliJson($output))->toMatchArray(['status' => 'denied', 'reason' => 'message_not_found'])
        ->and($authority->row($message)->new_status)->toBe('unused');
    Http::assertSentCount(1);
})->with(['database key', 'wildcard']);

test('a denied sender is directed to inspect the incoming message on its destination service', function (): void {
    $message = app(TalktoOutgoingMessageFactory::class)->create('peer', 'inventory.confirm', ['sample' => true], [
        'message_id' => 'failed-at-destination',
        'overall_status' => 'failed_final',
        'transport_status' => 'sent',
        'destination_receive_status' => 'received',
        'destination_action_status' => 'failed_final',
    ]);
    recoveryCliAuthority($message);

    [$code, $output] = recoveryCliRun(array_replace(recoveryCliInput($message->message_id), ['--execute' => true, '--json' => false]));

    expect($code)->toBe(1)->and($output)->toContain('Recovery denied.', 'destination_owns_failure', 'Inspect the incoming message on the destination service.')
        ->not->toContain('--force', 'locked_by', 'locked_at');
});

test('a pre-publication failure returns a definite dispatch failure without refunding the allowance', function (): void {
    Http::fake(['*' => Http::response('Unavailable.', 503)]);
    $message = recoveryCliFailedOutgoing();
    $authority = recoveryCliAuthority($message);
    TalktoDispatchTestHooks::set('dispatch.before_queue', fn () => throw new RuntimeException('private dispatch detail'));

    [$code, $output] = recoveryCliRun(array_replace(recoveryCliInput($message->message_id), ['--execute' => true]));

    expect($code)->toBe(1)
        ->and(recoveryCliJson($output))->toMatchArray(['status' => 'dispatch_failed', 'reason' => 'not_published', 'allowance_consumed' => true])
        ->and($output)->not->toContain('private dispatch detail')
        ->and($message->refresh()->locked_by)->toBeNull()
        ->and($authority->row($message)->new_status)->toBe('consumed');
    Http::assertSentCount(1);
});

test('uncertain transport returns an investigation result and keeps its original message protected', function (bool $json): void {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        if (++$calls === 1) {
            return Http::response('Unavailable.', 503);
        }

        throw new ConnectionException('private transport detail');
    });
    $message = recoveryCliFailedOutgoing();
    $authority = recoveryCliAuthority($message);
    [$code, $output] = recoveryCliRun(array_replace(recoveryCliInput($message->message_id), ['--execute' => true, '--json' => $json]));

    expect($code)->toBe(3)
        ->and($calls)->toBe(2)
        ->and($message->refresh()->locked_by)->toStartWith(TalktoDispatchClaimingService::CONTROLLED_RECOVERY_PREFIX)
        ->and($authority->row($message)->new_status)->toBe('consumed')
        ->and($output)->not->toContain('private transport detail', '--force', 'locked_by');
    if ($json) {
        expect(recoveryCliJson($output))->toMatchArray([
            'status' => 'investigation_required',
            'reason' => 'delivery_outcome_unknown',
            'http_status' => null,
            'transport_response_received' => false,
        ]);
    } else {
        expect($output)->toContain('Investigation required.', 'Recovery may already have executed.', 'Repeating recovery may be unsafe.');
    }
})->with([true, false]);

test('an unrecognized or thrown execution outcome produces sanitized investigation output', function (bool $throws): void {
    $contract = Mockery::mock(TalktoRecoveryContract::class);
    $call = $contract->shouldReceive('recover')->once();
    if ($throws) {
        $call->andThrow(new Symfony\Component\Console\Exception\RuntimeException('private provider detail'));
    } else {
        $call->andReturn(TalktoRecoveryResultData::fromEngineResult('recover', ['status' => 'future_status']));
    }
    app()->instance(TalktoRecoveryContract::class, $contract);

    [$code, $output] = recoveryCliRun(array_replace(recoveryCliInput('message'), ['--execute' => true]));

    expect($code)->toBe(3)
        ->and(recoveryCliJson($output))->toMatchArray([
            'status' => 'investigation_required',
            'reason' => $throws ? 'recovery_execution_unknown' : 'unrecognized_recovery_result',
            'eligible' => null,
            'allowance_consumed' => null,
            'http_status' => null,
        ])
        ->and($output)->not->toContain('private provider detail');
})->with([true, false]);

test('an output failure after executing recovery cannot be reported as invalid input', function (): void {
    Http::fake(['*' => Http::sequence()->pushStatus(503)->push(['received' => true, 'status' => 'queued'], 202)]);
    $message = recoveryCliFailedOutgoing();
    $authority = recoveryCliAuthority($message);
    $output = new class extends BufferedOutput
    {
        protected function doWrite(string $message, bool $newline): void
        {
            throw new Symfony\Component\Console\Exception\RuntimeException('The output stream closed.');
        }
    };

    $code = Artisan::call('talkto:recover-message', array_replace(recoveryCliInput($message->message_id), ['--execute' => true]), $output);

    expect($code)->toBe(3)
        ->and($message->attempts()->count())->toBe(2)
        ->and($authority->row($message)->new_status)->toBe('consumed');
    Http::assertSentCount(2);
});

function recoveryCliInput(string $messageId, string $direction = 'outgoing'): array
{
    return [
        'message_id' => $messageId,
        '--direction' => $direction,
        '--operator' => 'recovery-operator',
        '--reason' => $direction === 'incoming' ? 'handler_safety_verified' : 'peer_delivery_reconciled',
        '--request-id' => (string) Str::uuid(),
        '--no-interaction' => true,
        '--json' => true,
    ];
}

function recoveryCliRun(array $input): array
{
    return [Artisan::call('talkto:recover-message', $input), Artisan::output()];
}

function recoveryCliJson(string $output): array
{
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function recoveryCliAuthority(TalktoMessage $message): RecoveryAuthorityFixture
{
    $authority = RecoveryAuthorityFixture::install();
    $authority->operatorType = 'cli';
    $authority->seed($message);
    app()->instance(TalktoRecoveryAuthority::class, $authority);

    return $authority;
}

function recoveryCliFailedOutgoing(): TalktoMessage
{
    $message = app(TalktoOutgoingMessageFactory::class)->create('peer', 'inventory.confirm', ['example' => 'sensitive-cli-payload'], [
        'message_id' => 'cli-original-outgoing',
        'correlation_id' => 'cli-outgoing-correlation',
        'max_attempts' => 1,
    ]);
    (new SendTalktoMessage($message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));

    return $message->refresh();
}

function recoveryCliFailedIncoming(): TalktoMessage
{
    RecoveryCliHandler::$calls = 0;
    RecoveryCliHandler::$outcome = 'failed';
    config([
        'talkto.callbacks.enabled' => true,
        'talkto.callbacks.auto_dispatch' => true,
        'talkto.callbacks.reliable.enabled' => true,
        'talkto.dispatch_intents.enabled' => true,
        'talkto.dispatch_intents.publish_after_commit' => true,
        'talkto.incoming.peer' => [
            'secret' => 'synthetic-cli-signing-key',
            'allowed_commands' => ['inventory.command' => ['handler' => RecoveryCliHandler::class]],
        ],
        'queue.default' => 'database',
        'queue.connections.database' => [
            'driver' => 'database', 'connection' => 'sqlite', 'table' => 'jobs',
            'queue' => 'cli-recovery', 'retry_after' => 90, 'after_commit' => false,
        ],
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
    $payload = ['example' => 'sensitive-cli-payload'];
    $message = TalktoMessage::query()->create([
        'message_id' => 'cli-original-incoming',
        'correlation_id' => 'cli-incoming-correlation',
        'direction' => 'incoming',
        'source_service' => 'peer',
        'target_service' => 'testing',
        'command' => 'inventory.command',
        'overall_status' => 'queued',
        'destination_receive_status' => 'received',
        'destination_action_status' => 'queued',
        'payload' => $payload,
        'payload_hash' => app(TalktoPayloadHasher::class)->hash($payload),
        'max_attempts' => 1,
    ]);
    (new ProcessIncomingTalktoMessage($message->id))->handle();

    return $message->refresh();
}

function recoveryCliStoredRows(): array
{
    return collect([
        'talkto_messages', 'talkto_events', 'talkto_attempts', 'talkto_dead_letters',
        'talkto_dispatch_intents', 'jobs', RecoveryAuthorityFixture::TABLE,
    ])->filter(fn (string $table): bool => Schema::hasTable($table))
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

final class RecoveryCliHandler implements TalktoIncomingCommandHandler
{
    public static string $outcome = 'failed';

    public static int $calls = 0;

    public function handle(TalktoMessage $message): IncomingCommandResultContract
    {
        self::$calls++;

        return match (self::$outcome) {
            'succeeded' => TalktoIncomingCommandResult::succeeded(),
            'skipped' => TalktoIncomingCommandResult::skipped('private handler detail'),
            default => TalktoIncomingCommandResult::failedFinal('private handler detail'),
        };
    }
}
