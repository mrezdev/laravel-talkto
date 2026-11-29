<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mrezdev\LaravelTalkto\Contracts\ResultCallbackReceiverContract;
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\LaravelTalktoServiceProvider;
use Mrezdev\LaravelTalkto\Models\TalktoDeadLetter;
use Mrezdev\LaravelTalkto\Models\TalktoEvent;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoDispatchClaimingService;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;
use Mrezdev\LaravelTalkto\Services\TalktoMessageRecoveryService;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoPruningService;
use Mrezdev\LaravelTalkto\Services\TalktoRecoveryEligibility;
use Mrezdev\LaravelTalkto\Services\TalktoResultCallbackEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoStaleMessageRecoveryService;
use Mrezdev\LaravelTalkto\Support\TalktoDispatchTestHooks;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryAuthorityFixture;
use Mrezdev\LaravelTalkto\Tests\Fixtures\RecoveryMysqlIncomingHandler;
use Orchestra\Testbench\Foundation\Application;

$options = json_decode(getenv('TALKTO_RECOVERY_WORKER_OPTIONS') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
$database = getenv('TALKTO_RECOVERY_DATABASE') ?: '';
$directory = $options['directory'] ?? '';
$worker = $options['worker'] ?? '';

if (getenv('TALKTO_MYSQL_ENABLED') !== '1'
    || ! preg_match('/^talkto_recovery_concurrency_[a-f0-9]{24}$/', $database)
    || ! is_dir($directory)
    || ! preg_match('/^[a-z][a-z0-9-]*$/', $worker)) {
    throw new RuntimeException('An isolated recovery test database and barrier directory are required.');
}

$write = function (string $marker, array $data = []) use ($directory, $worker): void {
    $path = $directory.'/'.$worker.'.'.$marker;
    file_put_contents($path.'.writing', json_encode($data, JSON_THROW_ON_ERROR));
    rename($path.'.writing', $path);
};
$await = function (string $marker) use ($directory, $worker): void {
    $path = $directory.'/'.$worker.'.'.$marker;
    $deadline = microtime(true) + 20;

    while (! is_file($path)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for recovery test barrier '.$worker.'.'.$marker);
        }

        usleep(10000);
        clearstatcache();
    }
};

Application::create(options: ['extra' => [
    'providers' => [LaravelTalktoServiceProvider::class],
    'dont-discover' => ['*'],
]]);

config([
    'app.timezone' => 'UTC',
    'database.default' => 'sqlite',
    'database.connections.recovery_mysql' => [
        'driver' => 'mysql',
        'host' => getenv('TALKTO_MYSQL_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('TALKTO_MYSQL_PORT') ?: 3306),
        'database' => $database,
        'username' => getenv('TALKTO_MYSQL_USER') ?: 'root',
        'password' => getenv('TALKTO_MYSQL_PASSWORD') ?: '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
        'strict' => true,
        'timezone' => '+00:00',
    ],
    'talkto.database.connection' => 'recovery_mysql',
    'talkto.service' => 'testing',
    'talkto.outgoing.peer' => ['url' => 'https://peer.test', 'secret' => 'test-secret'],
    'talkto.outgoing.testing' => ['url' => 'https://source.test', 'secret' => 'test-secret'],
    'talkto.incoming.peer' => ['secret' => 'test-secret', 'allowed_commands' => ['talkto.result']],
    'talkto.retry.retryable_statuses' => ['failed_retryable', 'failed_final', 'waiting_to_send', 'sending'],
    'queue.default' => 'sync',
    'queue.connections.sync' => ['driver' => 'sync'],
]);
$incoming = ($options['direction'] ?? 'outgoing') === 'incoming';
if ($incoming) {
    config(RecoveryMysqlIncomingHandler::configuration());
    RecoveryMysqlIncomingHandler::$corrected = true;
}
date_default_timezone_set('UTC');
Carbon::setTestNow(Carbon::parse('2026-10-28 12:00:00 UTC')->addMinutes($options['advance_minutes'] ?? 0));

$db = DB::connection('recovery_mysql');
if ($incoming && ($options['pause_in_handler'] ?? false)) {
    RecoveryMysqlIncomingHandler::$beforeResult = function (TalktoMessage $message) use ($db, $write, $await): void {
        $write('handler-entered', ['lock' => $message->locked_by, 'transaction_level' => $db->transactionLevel()]);
        $await('release-handler');
    };
}
$db->statement('SET SESSION innodb_lock_wait_timeout = 12');
$connectionId = (int) $db->selectOne('SELECT CONNECTION_ID() AS id')->id;
$authority = new RecoveryAuthorityFixture($db);
app()->instance(TalktoRecoveryAuthority::class, $authority);

$lockAttempts = 0;
$db->beforeExecuting(function (string $sql) use (&$lockAttempts, $options, $write, $connectionId): void {
    if (! str_contains(strtolower($sql), 'for update') || ! str_contains($sql, 'talkto_messages')) {
        return;
    }

    $marker = match (++$lockAttempts) {
        1 => 'lock-attempt',
        2 => 'job-lock-attempt',
        3 => ($options['pause_transport'] ?? false) ? 'settlement-lock-attempt' : null,
        default => null,
    };

    if ($marker !== null) {
        $write($marker, ['connection_id' => $connectionId]);
    }
});

$paused = false;
DB::listen(function (QueryExecuted $event) use (&$paused, $db, $options, $write, $await, $connectionId): void {
    if ($paused || $event->connection !== $db || ! str_contains($event->sql, 'talkto_messages')) {
        return;
    }

    $sql = strtolower($event->sql);
    $lock = ($options['pause_after_lock'] ?? false) && str_contains($sql, 'for update');
    $prune = ($options['pause_after_selection'] ?? false)
        && str_starts_with($sql, 'select')
        && str_contains($sql, 'created_at')
        && str_contains($sql, 'order by');

    if ($lock || $prune) {
        $paused = true;
        $write($lock ? 'locked' : 'selected', ['connection_id' => $connectionId]);
        $await($lock ? 'release-lock' : 'release-selection');
    }
});

if ($options['fail_audit'] ?? false) {
    TalktoEvent::creating(function (TalktoEvent $event): void {
        if ($event->event_type === 'message_recovery_claimed') {
            throw new RuntimeException('Synthetic recovery audit failure.');
        }
    });
}

if ($options['pause_before_dispatch'] ?? false) {
    TalktoDispatchTestHooks::set('dispatch.before_queue', function (array $context) use ($options, $db, $write, $await): void {
        if ($context['operation'] !== 'controlled-recovery') {
            return;
        }

        $write('before-dispatch', [
            'transaction_level' => $db->transactionLevel(),
            'claim_id' => $context['claim_id'],
        ]);
        $await('release-dispatch');

        if ($options['reject_dispatch'] ?? false) {
            throw new RuntimeException('Synthetic rejection before queue publication.');
        }
    });
}

Http::preventStrayRequests();
Http::fake([
    'https://peer.test/*' => function () use ($options, $write, $await) {
        if ($options['pause_transport'] ?? false) {
            $write('transport-entered');
            $await('release-transport');
        }

        return ($options['fail_transport'] ?? false)
            ? Http::response('Transport failure.', 503)
            : Http::response(['received' => true, 'status' => 'queued'], $options['http_status'] ?? 200);
    },
]);

try {
    $operation = $options['operation'];
    $messageId = $options['message_id'];
    $summary = match ($operation) {
        'recover', 'recover-public' => recoverMysqlMessage($messageId, $incoming, $options['request_id'], $operation === 'recover-public'),
        'ordinary' => ordinaryMysqlRecoveryAttempts($messageId),
        'duplicate-incoming' => duplicateMysqlIncomingRecovery($messageId, $options['claim_id']),
        'success-callback' => deliverMysqlRecoveryCallback($messageId, TalktoIncomingCommandResult::succeeded(['handled' => true])),
        'failure-callback' => deliverMysqlRecoveryCallback($messageId, TalktoIncomingCommandResult::failedFinal('The peer reported a terminal failure.')),
        'prune' => app(TalktoPruningService::class)->prune($options['prune_type'] ?? 'all', 3600, 100, false),
        default => throw new RuntimeException('Unsupported recovery test worker operation.'),
    };
    $write('result', [
        'summary' => $summary,
        'http_requests' => Http::recorded()->count(),
        'handler_calls' => RecoveryMysqlIncomingHandler::$calls,
    ]);
} finally {
    TalktoDispatchTestHooks::reset();
    Carbon::setTestNow();
    DB::purge('recovery_mysql');
}

function recoverMysqlMessage(string $messageId, bool $incoming, string $requestId, bool $public): array
{
    $request = new TalktoRecoveryRequest(
        $messageId,
        $incoming ? 'incoming' : 'outgoing',
        'recovery-operator',
        'service',
        $incoming ? 'handler_safety_verified' : 'peer_idempotency_verified',
        $requestId,
    );

    return $public
        ? app(TalktoRecoveryContract::class)->recover($request)->toArray()
        : app(TalktoMessageRecoveryService::class)->recover($request);
}

function ordinaryMysqlRecoveryAttempts(string $messageId): array
{
    $message = TalktoMessage::query()->where('message_id', $messageId)->firstOrFail();
    $deadLetter = TalktoDeadLetter::query()->where('message_id', $messageId)->firstOrFail();
    $retry = app(TalktoDispatchClaimingService::class)->claimRetry($message, 'panel-retry', true);
    $dlqExitCode = Artisan::call('talkto:dlq-reprocess', ['--id' => $deadLetter->id, '--force' => true]);
    $dlqOutput = trim(Artisan::output());
    $stale = app(TalktoStaleMessageRecoveryService::class)->recover($message->direction, 1, 100, false);
    if ($message->isIncoming()) {
        (new ProcessIncomingTalktoMessage($message->id))->handle();
    } else {
        (new SendTalktoMessage($message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class));
    }

    return [
        'retry_claimed' => $retry->claimed,
        'dlq_exit_code' => $dlqExitCode,
        'dlq_output' => $dlqOutput,
        'stale_recovered' => $stale['recovered'],
    ];
}

function duplicateMysqlIncomingRecovery(string $messageId, string $claimId): array
{
    $message = TalktoMessage::query()->where('message_id', $messageId)->firstOrFail();
    $route = app(TalktoRecoveryEligibility::class)->incomingRuntime($message);
    if ($route === null) {
        throw new RuntimeException('The fixture could not resolve its recovery runtime.');
    }

    ProcessIncomingTalktoMessage::forControlledRecovery(
        $message->id, $claimId, TalktoRecoveryIdentity::fromMessage($message)->fingerprint, $route[1],
    )->handle();

    return [];
}

function deliverMysqlRecoveryCallback(string $messageId, TalktoIncomingCommandResult $result): array
{
    $message = TalktoMessage::query()->where('message_id', $messageId)->firstOrFail();
    $remote = new TalktoMessage([
        'message_id' => $message->message_id,
        'correlation_id' => $message->correlation_id,
        'source_service' => 'testing',
        'target_service' => 'peer',
        'direction' => 'incoming',
        'command' => $message->command,
    ]);

    config(['talkto.service' => 'peer']);
    try {
        $builder = app(TalktoResultCallbackEnvelopeBuilder::class);
        $envelope = $builder->buildEnvelope($remote, $result);
        $headers = $builder->buildHeaders($envelope, gmdate(DATE_ATOM));
    } finally {
        config(['talkto.service' => 'testing']);
    }

    return app(ResultCallbackReceiverContract::class)->receiveResult($envelope, $headers);
}
