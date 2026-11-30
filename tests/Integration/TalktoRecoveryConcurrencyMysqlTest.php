<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoEvent;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoDispatchClaimingService;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher;
use Mrezdev\LaravelTalkto\Services\TalktoReliableCallbackService;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryMysqlIncomingHandler;
use Mrezdev\LaravelTalkto\Tests\TestCase;
use Symfony\Component\Process\Process;

uses(TestCase::class);

test('mysql recovery claims serialize allowance consumption and preserve newer state', function (): void {
    if (getenv('TALKTO_MYSQL_ENABLED') !== '1') {
        throw new RuntimeException('Set TALKTO_MYSQL_ENABLED=1 for a disposable MySQL 8.x server with CREATE DATABASE permission.');
    }

    $host = getenv('TALKTO_MYSQL_HOST') ?: '127.0.0.1';
    $port = (int) (getenv('TALKTO_MYSQL_PORT') ?: 3306);
    $username = getenv('TALKTO_MYSQL_USER') ?: 'root';
    $password = getenv('TALKTO_MYSQL_PASSWORD') ?: '';
    $admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    expect((string) $admin->query('SELECT VERSION()')->fetchColumn())->toMatch('/^8\./')->not->toContain('MariaDB');

    $suffix = bin2hex(random_bytes(12));
    $database = 'talkto_recovery_concurrency_'.$suffix;
    $directory = sys_get_temp_dir().'/talkto-recovery-barriers-'.$suffix;
    $admin->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $processes = [];

    try {
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Could not create the recovery test barrier directory.');
        }

        config([
            'database.connections.recovery_mysql' => [
                'driver' => 'mysql', 'host' => $host, 'port' => $port, 'database' => $database,
                'username' => $username, 'password' => $password,
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'timezone' => '+00:00',
            ],
            'talkto.database.connection' => 'recovery_mysql',
            'talkto.outgoing.peer' => ['url' => 'https://peer.test', 'secret' => 'test-secret'],
        ]);

        $migrations = glob(__DIR__.'/../../database/migrations/*.php');
        sort($migrations);

        foreach ($migrations as $migration) {
            (require $migration)->up();
        }

        $authority = RecoveryAuthorityFixture::install();
        Http::preventStrayRequests();
        Http::fake(['https://peer.test/*' => Http::response('Transport rejected.', 503)]);
        $seed = function (string $name) use ($authority): TalktoMessage {
            Carbon::setTestNow(Carbon::parse('2026-10-28 10:00:00 UTC'));
            $payload = ['synthetic' => $name];
            $message = TalktoMessage::query()->create([
                'message_id' => $name,
                'direction' => 'outgoing',
                'source_service' => 'testing',
                'target_service' => 'peer',
                'command' => 'domain.command',
                'correlation_id' => 'recovery-'.$name,
                'idempotency_key' => $name,
                'payload' => $payload,
                'payload_hash' => app(TalktoPayloadHasher::class)->hash($payload),
                'overall_status' => 'waiting_to_send',
                'transport_status' => 'pending',
                'source_action_status' => 'succeeded_assumed',
                'max_attempts' => 1,
            ]);
            (new SendTalktoMessage($message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));
            $message->refresh();
            expect($message->overall_status)->toBe('failed_final')
                ->and($message->attempts)->toBe(1);
            $authority->seed($message);

            return $message;
        };
        $environment = [
            'TALKTO_MYSQL_ENABLED' => '1',
            'TALKTO_MYSQL_HOST' => $host,
            'TALKTO_MYSQL_PORT' => (string) $port,
            'TALKTO_MYSQL_USER' => $username,
            'TALKTO_MYSQL_PASSWORD' => $password,
            'TALKTO_RECOVERY_DATABASE' => $database,
        ];
        $start = function (string $worker, TalktoMessage $message, array $options = []) use ($environment, $directory, &$processes): Process {
            $settings = [
                'directory' => $directory,
                'worker' => $worker,
                'message_id' => $message->message_id,
                'operation' => 'recover',
                'request_id' => (string) Str::uuid(),
                ...$options,
            ];
            $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/RecoveryMysqlWorker.php'], dirname(__DIR__, 2), [
                ...$environment,
                'TALKTO_RECOVERY_WORKER_OPTIONS' => json_encode($settings, JSON_THROW_ON_ERROR),
            ]);
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;

            return $process;
        };
        $waitForContender = function (string $first, Process $owner, string $second, Process $contender) use ($admin, $directory): void {
            $locked = recoveryMysqlAwait($directory, $first, 'locked', $owner);
            $attempt = recoveryMysqlAwait($directory, $second, 'lock-attempt', $contender);

            expect($attempt['connection_id'])->not->toBe($locked['connection_id']);
            recoveryMysqlObserveLockWait($admin, $attempt['connection_id'], $locked['connection_id'], $contender, $second);
            touch($directory.'/'.$first.'.release-lock');
        };
        $eventCount = fn (TalktoMessage $message, string $type): int => TalktoEvent::query()
            ->where('message_id', $message->message_id)
            ->where('event_type', $type)
            ->count();

        foreach (['same-request', 'different-request', 'audit-rollback'] as $scenario) {
            $message = $seed($scenario);
            $first = $scenario.'-first';
            $second = $scenario.'-second';
            $requestId = (string) Str::uuid();
            $firstFails = $scenario === 'audit-rollback';
            $owner = $start($first, $message, [
                'request_id' => $requestId,
                'pause_after_lock' => true,
                'pause_before_dispatch' => ! $firstFails,
                'fail_audit' => $firstFails,
            ]);
            recoveryMysqlAwait($directory, $first, 'locked', $owner);
            $contenderRequestId = $scenario === 'same-request' ? $requestId : (string) Str::uuid();
            $contender = $start($second, $message, [
                'request_id' => $contenderRequestId,
            ]);
            $waitForContender($first, $owner, $second, $contender);

            if (! $firstFails) {
                $dispatch = recoveryMysqlAwait($directory, $first, 'before-dispatch', $owner);
                expect($dispatch['transaction_level'])->toBe(0)
                    ->and($dispatch['claim_id'])->toStartWith('dispatch-claim:controlled-recovery:')
                    ->and($message->fresh()->locked_by)->toBe($dispatch['claim_id'])
                    ->and($authority->row($message)->new_status)->toBe('consumed');
                $contenderResult = recoveryMysqlFinish($directory, $second, $contender);
                expect($contenderResult['http_requests'])->toBe(0)
                    ->and($contenderResult['summary']['reason'])->toBe('recovery_allowance_consumed')
                    ->and($contenderResult['summary']['allowance']['duplicate_request'])->toBe($scenario === 'same-request');
                touch($directory.'/'.$first.'.release-dispatch');
            } else {
                $contenderResult = recoveryMysqlFinish($directory, $second, $contender);
                expect($contenderResult['http_requests'])->toBe(1)
                    ->and($contenderResult['summary']['status'])->toBe('completed');
            }

            $ownerResult = recoveryMysqlFinish($directory, $first, $owner);
            $consumedBy = json_decode($authority->row($message)->meta, true, flags: JSON_THROW_ON_ERROR)['consumed_by'];
            expect($ownerResult['http_requests'])->toBe($firstFails ? 0 : 1)
                ->and($authority->row($message)->new_status)->toBe('consumed')
                ->and($consumedBy)->toBe($firstFails ? $contenderRequestId : $requestId)
                ->and($message->fresh()->overall_status)->toBe('destination_received')
                ->and($message->fresh()->attempts)->toBe(2)
                ->and($eventCount($message, 'message_recovery_authorized'))->toBe(1)
                ->and($eventCount($message, 'message_recovery_claimed'))->toBe(1);

            if (! $firstFails) {
                expect($ownerResult['summary']['status'])->toBe('completed');
            } else {
                expect($ownerResult['summary']['reason'])->toBe('recovery_claim_failed');
            }
        }

        $message = $seed('prune-race');
        $pruner = $start('pruner', $message, ['operation' => 'prune', 'pause_after_selection' => true]);
        recoveryMysqlAwait($directory, 'pruner', 'selected', $pruner);
        $owner = $start('prune-owner', $message, ['pause_before_dispatch' => true, 'fail_transport' => true]);
        recoveryMysqlAwait($directory, 'prune-owner', 'before-dispatch', $owner);

        $ordinary = $start('ordinary', $message, ['operation' => 'ordinary', 'advance_minutes' => 30]);
        $ordinaryResult = recoveryMysqlFinish($directory, 'ordinary', $ordinary);
        expect($ordinaryResult['summary'])->toMatchArray([
            'retry_claimed' => false,
            'dlq_exit_code' => 0,
            'stale_recovered' => 0,
        ])
            ->and($ordinaryResult['summary']['dlq_output'])->toContain('dispatched=0', 'claimed=0')
            ->and($ordinaryResult['http_requests'])->toBe(0);

        touch($directory.'/pruner.release-selection');
        $pruned = recoveryMysqlFinish($directory, 'pruner', $pruner);
        expect($pruned['summary']['types']['messages']['candidates'])->toBeGreaterThan(0)
            ->and($message->fresh())->toBeInstanceOf(TalktoMessage::class)
            ->and($authority->row($message)->new_status)->toBe('consumed');
        touch($directory.'/prune-owner.release-dispatch');

        $failed = recoveryMysqlFinish($directory, 'prune-owner', $owner);
        expect($failed['http_requests'])->toBe(1)
            ->and($failed['summary'])->toMatchArray(['status' => 'investigation_required', 'reason' => 'delivery_outcome_unknown'])
            ->and($message->fresh()->overall_status)->toBe('failed_final')
            ->and($message->fresh()->locked_by)->toStartWith('dispatch-claim:controlled-recovery:');
        $newRequest = $start('after-prune', $message);
        $denied = recoveryMysqlFinish($directory, 'after-prune', $newRequest);
        expect($denied['http_requests'])->toBe(0)
            ->and($denied['summary']['reason'])->toBe('recovery_allowance_consumed')
            ->and($authority->row($message)->new_status)->toBe('consumed')
            ->and($message->fresh()->attempts)->toBe(2);

        $ordinary = $start('ordinary-after-uncertainty', $message, ['operation' => 'ordinary', 'advance_minutes' => 60]);
        $ordinaryResult = recoveryMysqlFinish($directory, 'ordinary-after-uncertainty', $ordinary);
        expect($ordinaryResult['summary'])->toMatchArray(['retry_claimed' => false, 'stale_recovered' => 0])
            ->and($ordinaryResult['summary']['dlq_output'])->toContain('dispatched=0', 'claimed=0')
            ->and($ordinaryResult['http_requests'])->toBe(0);

        $message = $seed('early-callback-race');
        $sender = $start('early-sender', $message, ['pause_transport' => true, 'fail_transport' => true]);
        recoveryMysqlAwait($directory, 'early-sender', 'transport-entered', $sender);
        $receiver = $start('early-receiver', $message, ['operation' => 'success-callback']);
        $received = recoveryMysqlFinish($directory, 'early-receiver', $receiver);
        expect($received['summary'])->toMatchArray(['accepted' => true, 'status' => 'applied'])
            ->and($message->fresh()->overall_status)->toBe('completed');
        touch($directory.'/early-sender.release-transport');

        $result = recoveryMysqlFinish($directory, 'early-sender', $sender);
        expect($result['summary'])->toMatchArray([
            'status' => 'completed',
            'reason' => 'destination_result_confirmed',
            'http_status' => 503,
            'transport_response_received' => true,
        ])->and($message->fresh()->locked_by)->toBeNull()
            ->and($message->attempts()->orderByDesc('id')->firstOrFail()->http_status)->toBe(503)
            ->and($authority->row($message)->new_status)->toBe('consumed');

        foreach ([202 => 'sent', 503 => 'failed_final'] as $httpStatus => $transportStatus) {
            $scenario = 'early-failure-'.$httpStatus;
            $message = $seed($scenario);
            $originalAttempt = $message->attempts()->sole()->getRawOriginal();
            $sender = $start($scenario.'-sender', $message, [
                'pause_transport' => true,
                'fail_transport' => $httpStatus === 503,
                'http_status' => $httpStatus,
            ]);
            recoveryMysqlAwait($directory, $scenario.'-sender', 'transport-entered', $sender);
            $claimId = $message->fresh()->locked_by;
            $receiver = $start($scenario.'-receiver', $message, [
                'operation' => 'failure-callback',
                'pause_after_lock' => true,
            ]);
            $held = recoveryMysqlAwait($directory, $scenario.'-receiver', 'locked', $receiver);
            touch($directory.'/'.$scenario.'-sender.release-transport');
            $settling = recoveryMysqlAwait($directory, $scenario.'-sender', 'settlement-lock-attempt', $sender);
            recoveryMysqlObserveLockWait($admin, $settling['connection_id'], $held['connection_id'], $sender, $scenario.'-sender');

            $ordinary = $start($scenario.'-ordinary', $message, ['operation' => 'ordinary', 'advance_minutes' => 60]);
            $waiting = recoveryMysqlAwait($directory, $scenario.'-ordinary', 'lock-attempt', $ordinary);
            recoveryMysqlObserveLockWait($admin, $waiting['connection_id'], $held['connection_id'], $ordinary, $scenario.'-ordinary', $settling['connection_id']);
            touch($directory.'/'.$scenario.'-receiver.release-lock');

            $reported = recoveryMysqlFinish($directory, $scenario.'-receiver', $receiver)['summary'];
            expect($reported)->toMatchArray(['accepted' => true, 'status' => 'applied']);
            $result = recoveryMysqlFinish($directory, $scenario.'-sender', $sender);
            expect($result['summary'])->toMatchArray([
                'status' => 'investigation_required',
                'reason' => $httpStatus === 202 ? 'destination_outcome_unknown' : 'delivery_outcome_unknown',
                'transport_outcome' => $httpStatus === 202 ? 'transport_completed' : 'delivery_outcome_unknown',
                'destination_outcome' => 'destination_failure_reported',
                'destination_status' => 'failed_final',
                'callback_message_id' => $reported['message_id'],
                'http_status' => $httpStatus,
                'transport_response_received' => true,
            ])->and($result['http_requests'])->toBe(1);
            $message->refresh();
            $attempt = $message->attempts()->orderByDesc('id')->firstOrFail();
            expect($message->overall_status)->toBe('failed_final')
                ->and($message->destination_action_status)->toBe('failed_final')
                ->and($message->transport_status)->toBe($transportStatus)
                ->and($message->locked_by)->toBe($claimId)
                ->and($attempt->status)->toBe($transportStatus)
                ->and($attempt->http_status)->toBe($httpStatus)
                ->and($attempt->error_class)->toBe($httpStatus === 202 ? null : 'http_error')
                ->and($attempt->response_excerpt)->toContain($httpStatus === 202 ? 'queued' : 'Transport failure.')
                ->and($attempt->meta['recovery_claim_id'])->toBe($claimId)
                ->and($message->attempts()->orderBy('id')->firstOrFail()->getRawOriginal())->toBe($originalAttempt)
                ->and($authority->row($message)->new_status)->toBe('consumed');

            $ordinaryResult = recoveryMysqlFinish($directory, $scenario.'-ordinary', $ordinary);
            expect($ordinaryResult['summary'])->toMatchArray(['retry_claimed' => false, 'stale_recovered' => 0])
                ->and($ordinaryResult['summary']['dlq_output'])->toContain('dispatched=0', 'claimed=0')
                ->and($ordinaryResult['http_requests'])->toBe(0);

            $pruner = $start($scenario.'-pruner', $message, ['operation' => 'prune', 'prune_type' => 'messages']);
            recoveryMysqlFinish($directory, $scenario.'-pruner', $pruner);
            expect($message->fresh()->locked_by)->toBe($claimId)
                ->and($attempt->fresh()->http_status)->toBe($httpStatus);

            $success = $start($scenario.'-success', $message, ['operation' => 'success-callback']);
            expect(recoveryMysqlFinish($directory, $scenario.'-success', $success)['summary'])
                ->toMatchArray(['accepted' => true, 'status' => 'applied'])
                ->and($message->fresh()->overall_status)->toBe('completed')
                ->and($message->fresh()->destination_action_status)->toBe('succeeded')
                ->and($message->fresh()->locked_by)->toBeNull()
                ->and($attempt->fresh()->status)->toBe($transportStatus)
                ->and($attempt->fresh()->http_status)->toBe($httpStatus)
                ->and($authority->row($message)->new_status)->toBe('consumed');
        }

        $message = $seed('stale-early-failure');
        $sender = $start('stale-sender', $message, ['pause_transport' => true, 'http_status' => 202]);
        recoveryMysqlAwait($directory, 'stale-sender', 'transport-entered', $sender);
        $receiver = $start('stale-receiver', $message, ['operation' => 'failure-callback']);
        expect(recoveryMysqlFinish($directory, 'stale-receiver', $receiver)['summary'])
            ->toMatchArray(['accepted' => true, 'status' => 'applied']);
        $attempt = $message->attempts()->orderByDesc('id')->firstOrFail();
        $beforeSettlement = $attempt->getRawOriginal();
        // Simulate another actor replacing the claim while the old response is outstanding.
        $newerClaim = app(TalktoDispatchClaimingService::class)->newClaimId('controlled-recovery');
        $message->fresh()->forceFill(['locked_by' => $newerClaim])->save();
        touch($directory.'/stale-sender.release-transport');
        $result = recoveryMysqlFinish($directory, 'stale-sender', $sender);
        expect($result['summary']['status'])->toBe('investigation_required')
            ->and($message->fresh()->locked_by)->toBe($newerClaim)
            ->and($message->fresh()->overall_status)->toBe('failed_final')
            ->and($attempt->fresh()->getRawOriginal())->toBe($beforeSettlement)
            ->and($authority->row($message)->new_status)->toBe('consumed');

        $message = $seed('compensation-race');
        $owner = $start('compensation', $message, ['pause_before_dispatch' => true, 'reject_dispatch' => true]);
        recoveryMysqlAwait($directory, 'compensation', 'before-dispatch', $owner);
        // A separate session has already persisted a newer successful result.
        $message->fresh()->forceFill([
            'overall_status' => 'completed',
            'transport_status' => 'sent',
            'destination_action_status' => 'succeeded',
            'locked_at' => null,
            'locked_by' => null,
        ])->save();
        touch($directory.'/compensation.release-dispatch');

        $rejected = recoveryMysqlFinish($directory, 'compensation', $owner);
        expect($rejected['http_requests'])->toBe(0)
            ->and($rejected['summary'])->toMatchArray(['status' => 'investigation_required', 'reason' => 'claim_state_changed'])
            ->and($message->fresh()->overall_status)->toBe('completed')
            ->and($message->fresh()->destination_action_status)->toBe('succeeded')
            ->and($authority->row($message)->new_status)->toBe('consumed');

        config(RecoveryMysqlIncomingHandler::configuration());
        (require __DIR__.'/../../database/dispatch-intents/2026_10_28_000001_create_talkto_dispatch_intents_table.php')->up();
        $db = DB::connection('recovery_mysql');
        $db->statement('CREATE TABLE jobs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, queue VARCHAR(255) NOT NULL, payload LONGTEXT NOT NULL, attempts TINYINT UNSIGNED NOT NULL, reserved_at INT UNSIGNED NULL, available_at INT UNSIGNED NOT NULL, created_at INT UNSIGNED NOT NULL, INDEX jobs_queue_index(queue)) ENGINE=InnoDB');
        $message = TalktoMessage::query()->create([
            'message_id' => 'incoming-terminal-recovery',
            'direction' => 'incoming',
            'source_service' => 'peer',
            'target_service' => 'testing',
            'command' => 'domain.command',
            'correlation_id' => 'incoming-terminal-correlation',
            'payload' => ['synthetic' => true],
            'payload_hash' => app(TalktoPayloadHasher::class)->hash(['synthetic' => true]),
            'overall_status' => 'queued',
            'destination_receive_status' => 'received',
            'destination_action_status' => 'queued',
            'max_attempts' => 1,
        ]);
        RecoveryMysqlIncomingHandler::$corrected = false;
        (new ProcessIncomingTalktoMessage($message->id))->handle();
        $message->refresh();
        $failedAttempt = $message->attempts()->sole();
        $original = $failedAttempt->getRawOriginal();
        $failedCallback = TalktoMessage::query()->where('direction', 'outgoing')
            ->where('parent_message_id', $message->message_id)->sole();
        expect($message->overall_status)->toBe('failed_final')
            ->and($message->destination_action_status)->toBe('failed_final')
            ->and($message->next_retry_at)->toBeNull()
            ->and($failedAttempt->status)->toBe('failed_final')
            ->and($failedAttempt->error_class)->toBe(QueryException::class)
            ->and($failedAttempt->meta)->not->toHaveKey('result_meta')
            ->and($eventCount($message, 'retry_exhausted'))->toBe(1)
            ->and($failedCallback->payload)->toMatchArray([
                'status' => 'failed_final',
                'error_class' => QueryException::class,
            ])
            ->and($failedCallback->payload['meta'])->toMatchArray(['source' => 'handler_exception', 'unexpected_exception' => true])
            ->and($db->table('jobs')->count())->toBe(1);
        $authority->seed($message);
        $authority->recordHandlerException($message, $failedAttempt);

        $owner = $start('incoming-owner', $message, [
            'direction' => 'incoming',
            'operation' => 'recover-public',
            'pause_after_lock' => true,
            'pause_before_dispatch' => true,
        ]);
        recoveryMysqlAwait($directory, 'incoming-owner', 'locked', $owner);
        $contender = $start('incoming-contender', $message, ['direction' => 'incoming', 'operation' => 'recover-public']);
        $waitForContender('incoming-owner', $owner, 'incoming-contender', $contender);
        $dispatch = recoveryMysqlAwait($directory, 'incoming-owner', 'before-dispatch', $owner);
        $repeated = recoveryMysqlFinish($directory, 'incoming-contender', $contender);
        expect($repeated['summary'])->toMatchArray([
            'operation' => 'recover',
            'status' => 'denied',
            'reason' => 'recovery_allowance_consumed',
            'allowance_consumed' => true,
        ])
            ->and($repeated['handler_calls'])->toBe(0)
            ->and($dispatch['transaction_level'])->toBe(0);

        $duplicate = $start('incoming-duplicate', $message, [
            'direction' => 'incoming',
            'operation' => 'duplicate-incoming',
            'claim_id' => $dispatch['claim_id'],
            'pause_after_lock' => true,
            'pause_in_handler' => true,
        ]);
        $holding = recoveryMysqlAwait($directory, 'incoming-duplicate', 'locked', $duplicate);
        touch($directory.'/incoming-owner.release-dispatch');
        $waiting = recoveryMysqlAwait($directory, 'incoming-owner', 'job-lock-attempt', $owner);
        recoveryMysqlObserveLockWait($admin, $waiting['connection_id'], $holding['connection_id'], $owner, 'incoming-owner');
        touch($directory.'/incoming-duplicate.release-lock');

        $handling = recoveryMysqlAwait($directory, 'incoming-duplicate', 'handler-entered', $duplicate);
        expect($handling['lock'])->toStartWith(TalktoReliableCallbackService::CONTROLLED_LOCK_PREFIX)
            ->and($handling['transaction_level'])->toBe(0)
            ->and($message->fresh()->locked_by)->toBe($handling['lock'])
            ->and($message->attempts()->orderByDesc('id')->firstOrFail()->meta['recovery_claim_id'])->toBe($dispatch['claim_id']);

        $ordinary = $start('incoming-ordinary', $message, ['direction' => 'incoming', 'operation' => 'ordinary', 'advance_minutes' => 60]);
        $ordinaryResult = recoveryMysqlFinish($directory, 'incoming-ordinary', $ordinary);
        expect($ordinaryResult['summary'])->toMatchArray(['retry_claimed' => false, 'stale_recovered' => 0])
            ->and($ordinaryResult['summary']['dlq_output'])->toContain('dispatched=0', 'claimed=0')
            ->and($ordinaryResult['handler_calls'])->toBe(0);

        touch($directory.'/incoming-duplicate.release-handler');
        $winner = recoveryMysqlFinish($directory, 'incoming-duplicate', $duplicate);
        $miss = recoveryMysqlFinish($directory, 'incoming-owner', $owner);
        expect($winner['handler_calls'])->toBe(1)
            ->and($miss['handler_calls'])->toBe(0)
            ->and($miss['summary'])->toMatchArray(['operation' => 'recover', 'allowance_consumed' => true])
            ->and($message->fresh()->overall_status)->toBe('succeeded')
            ->and($message->fresh()->locked_by)->toBeNull()
            ->and($message->fresh()->retry_count)->toBe(0)
            ->and($message->attempts()->count())->toBe(2)
            ->and($message->attempts()->orderBy('id')->firstOrFail()->getRawOriginal())->toBe($original)
            ->and($db->table('jobs')->count())->toBe(2)
            ->and($authority->row($message)->new_status)->toBe('consumed');
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }

        Carbon::setTestNow();
        DB::purge('recovery_mysql');
        $admin->exec("DROP DATABASE `{$database}`");

        if (is_dir($directory)) {
            foreach (glob($directory.'/*') as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            rmdir($directory);
        }
    }
});

function recoveryMysqlAwait(string $directory, string $worker, string $marker, Process $process): array
{
    $path = $directory.'/'.$worker.'.'.$marker;
    $deadline = microtime(true) + 20;

    while (! is_file($path)) {
        if (! $process->isRunning()) {
            $reason = $process->getErrorOutput();
            $resultPath = $directory.'/'.$worker.'.result';
            if (is_file($resultPath)) {
                $result = json_decode(file_get_contents($resultPath), true, flags: JSON_THROW_ON_ERROR);
                $reason = $result['summary']['reason'] ?? $result['summary']['status'] ?? $reason;
            }

            throw new RuntimeException('Recovery worker stopped before '.$marker.': '.$reason);
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out awaiting recovery worker '.$worker.'.'.$marker);
        }

        usleep(10000);
        clearstatcache();
    }

    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

function recoveryMysqlObserveLockWait(
    PDO $admin,
    int $waiting,
    int $blocking,
    Process $contender,
    string $worker,
    ?int $queuedAhead = null,
): void {
    $statement = $admin->prepare(<<<'SQL'
        SELECT requester.PROCESSLIST_ID AS waiting_connection_id,
            blocker.PROCESSLIST_ID AS blocking_connection_id,
            waits.REQUESTING_ENGINE_LOCK_ID AS requested_lock_id,
            waits.BLOCKING_ENGINE_LOCK_ID AS blocking_lock_id
        FROM performance_schema.data_lock_waits AS waits
        JOIN performance_schema.threads AS requester ON requester.THREAD_ID = waits.REQUESTING_THREAD_ID
        JOIN performance_schema.threads AS blocker ON blocker.THREAD_ID = waits.BLOCKING_THREAD_ID
        WHERE waits.ENGINE = 'INNODB' AND requester.PROCESSLIST_ID IN (?, ?)
        SQL);
    $deadline = microtime(true) + 8;

    do {
        $statement->execute([$waiting, $queuedAhead ?? $waiting]);
        $waits = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        if (recoveryMysqlMatchesLockWait($waits, $waiting, $blocking, $queuedAhead)) {
            return;
        }

        if (! $contender->isRunning()) {
            throw new RuntimeException("Recovery worker {$worker} stopped before the lock wait was observed: ".$contender->getErrorOutput());
        }

        usleep(20000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException("Expected InnoDB lock wait was not observed for {$worker}: ".json_encode([
        'waiting_connection_id' => $waiting,
        'blocking_connection_id' => $blocking,
        'queued_ahead_connection_id' => $queuedAhead,
        'observed_waits' => $waits,
    ], JSON_THROW_ON_ERROR));
}

function recoveryMysqlMatchesLockWait(array $waits, int $waiting, int $blocking, ?int $queuedAhead): bool
{
    $queuedRequests = [];
    foreach ($waits as $wait) {
        if ((int) $wait['blocking_connection_id'] !== $blocking) {
            continue;
        }

        $requester = (int) $wait['waiting_connection_id'];
        if ($requester === $waiting) {
            return true;
        }
        if ($requester === $queuedAhead) {
            $queuedRequests[$wait['requested_lock_id']] = true;
        }
    }

    // The sender can block the ordinary worker with its still-pending lock request for the same record.
    foreach ($waits as $wait) {
        if ((int) $wait['waiting_connection_id'] === $waiting
            && (int) $wait['blocking_connection_id'] === $queuedAhead
            && isset($queuedRequests[$wait['blocking_lock_id']])) {
            return true;
        }
    }

    return false;
}

function recoveryMysqlFinish(string $directory, string $worker, Process $process): array
{
    $process->wait();
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

    return json_decode(file_get_contents($directory.'/'.$worker.'.result'), true, flags: JSON_THROW_ON_ERROR);
}
