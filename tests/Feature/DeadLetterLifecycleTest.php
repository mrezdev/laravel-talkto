<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Jobs\ProcessIncomingTalktoMessage;
use Mrezdev\LaravelTalkto\Jobs\SendTalktoMessage;
use Mrezdev\LaravelTalkto\Models\TalktoDeadLetter;
use Mrezdev\LaravelTalkto\Models\TalktoEvent;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoDeadLetterQueue;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResolver;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingEnvelopeBuilder;
use Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher;
use Mrezdev\LaravelTalkto\Services\TalktoRetryPolicy;

beforeEach(function (): void {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

    expect($this->artisan('migrate')->run())->toBe(0);

    config([
        'talkto.service' => 'testing',
        'talkto.retry.enabled' => true,
        'talkto.retry.outgoing_enabled' => true,
        'talkto.retry.incoming_enabled' => true,
        'talkto.retry.max_attempts' => 5,
        'talkto.retry.backoff_seconds' => [10, 30, 60],
        'talkto.dead_letter.enabled' => true,
        'talkto.dead_letter.auto_store_on_final_failure' => true,
        'talkto.dead_letter.allow_reprocess' => true,
        'talkto.outgoing.peer' => [
            'url' => 'https://peer.test',
            'secret' => 'secret',
            'endpoint' => '/api/talkto/receive',
        ],
    ]);
});

test('mark reprocessed for message only marks matching reprocessing rows and records event', function (): void {
    $message = p06DlqOutgoingMessage('p06-dlq-reprocessed');
    $otherMessage = p06DlqOutgoingMessage('p06-dlq-open-untouched');
    $open = p06DlqRow($otherMessage, TalktoDeadLetterQueue::STATUS_OPEN);
    $reprocessing = p06DlqRow($message, TalktoDeadLetterQueue::STATUS_REPROCESSING);

    $marked = app(TalktoDeadLetterQueue::class)->markReprocessedForMessage($message);

    expect($marked?->id)->toBe($reprocessing->id)
        ->and($marked->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_REPROCESSED)
        ->and($open->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_OPEN)
        ->and(TalktoEvent::query()->where('message_id', $message->message_id)->where('event_type', 'dead_letter_reprocessed')->exists())->toBeTrue();
});

test('successful outgoing reprocess marks matching dead letter reprocessed', function (): void {
    config(['queue.default' => 'sync']);
    Http::fake(['*' => Http::sequence()
        ->push('Temporary failure.', 503)
        ->push(['received' => true, 'status' => 'queued'])]);
    $message = p06DlqOutgoingMessage('p06-outgoing-reprocess-success', [
        'max_attempts' => 1,
    ]);

    (new SendTalktoMessage($message->id))->handle(app(TalktoOutgoingEnvelopeBuilder::class), app(TalktoRetryPolicy::class));

    $deadLetter = TalktoDeadLetter::query()->where('message_id', $message->message_id)->sole();
    expect($message->fresh()->overall_status)->toBe('failed_final')
        ->and($message->fresh()->attempts)->toBe(1)
        ->and($deadLetter->status)->toBe(TalktoDeadLetterQueue::STATUS_OPEN);

    expect(Artisan::call('talkto:dlq-reprocess', [
        '--id' => $deadLetter->id,
        '--direction' => 'outgoing',
    ]))->toBe(0)
        ->and(Artisan::output())->toContain('eligible=1 dispatched=1');

    Http::assertSentCount(2);
    expect($message->fresh()->overall_status)->toBe('destination_received')
        ->and($message->fresh()->attempts)->toBe(2)
        ->and($message->fresh()->retry_count)->toBe(0)
        ->and($deadLetter->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_REPROCESSED)
        ->and($deadLetter->fresh()->reprocess_count)->toBe(1)
        ->and(TalktoEvent::query()->where('message_id', $message->message_id)->where('event_type', 'dead_letter_reprocessed')->exists())->toBeTrue();
});

test('incoming retry and dead letter recovery preserve message identity and failed attempts', function (): void {
    config([
        'queue.default' => 'sync',
        'talkto.callbacks.enabled' => false,
        'talkto.dispatch_intents.enabled' => false,
    ]);
    $this->freezeTime();

    $message = p06DlqIncomingMessage('incoming-reprocess-after-retry-exhaustion', [
        'correlation_id' => 'original-correlation',
        'parent_message_id' => 'original-parent',
        'business_key' => 'original-business-key',
        'idempotency_key' => 'original-idempotency-key',
        'schema_version' => 2,
        'max_attempts' => 2,
    ]);
    expect($message->idempotency_fingerprint)->toBeString();

    $identity = $message->only([
        'id', 'message_id', 'correlation_id', 'parent_message_id', 'business_key', 'idempotency_key',
        'idempotency_fingerprint', 'payload', 'payload_hash', 'schema_version', 'source_service',
        'target_service', 'command', 'direction',
    ]);
    $failure = TalktoIncomingCommandResult::failedRetryable('Temporary failure.');
    $handler = Mockery::mock(TalktoIncomingCommandHandler::class);
    $handler->shouldReceive('handle')->times(3)->andReturn($failure, $failure, TalktoIncomingCommandResult::succeeded());
    $resolver = Mockery::mock(TalktoIncomingCommandResolver::class);
    $resolver->shouldReceive('resolve')->andReturn($handler);
    app()->instance(TalktoIncomingCommandResolver::class, $resolver);

    (new ProcessIncomingTalktoMessage($message->id))->handle();

    $firstAttempt = $message->attempts()->sole();
    expect($firstAttempt->status)->toBe('failed_retryable')
        ->and($message->fresh()->retry_count)->toBe(1);

    $this->travel(15)->seconds();
    expect(Artisan::call('talkto:retry-failed', ['--direction' => 'incoming']))->toBe(0)
        ->and(Artisan::output())->toContain('eligible=1 dispatched=1')
        ->and(TalktoMessage::query()->sole()->only(array_keys($identity)))->toBe($identity)
        ->and($firstAttempt->fresh()->getAttributes())->toBe($firstAttempt->getAttributes())
        ->and($message->fresh()->overall_status)->toBe('failed_final')
        ->and($message->fresh()->retry_count)->toBe(1)
        ->and($message->fresh()->attempts)->toBe(2);

    $failedAttempts = $message->attempts()->orderBy('attempt_no')->get();
    $deadLetter = TalktoDeadLetter::query()->where('message_id', $message->message_id)->sole();
    expect(Artisan::call('talkto:retry-failed', ['--direction' => 'incoming']))->toBe(0)
        ->and(Artisan::output())->toContain('eligible=0 dispatched=0');

    expect(Artisan::call('talkto:dlq-reprocess', [
        '--message-id' => $message->message_id,
        '--direction' => 'incoming',
    ]))->toBe(0)
        ->and(Artisan::output())->toContain('eligible=1 dispatched=1');

    $recovered = TalktoMessage::query()->sole();
    $attempts = $recovered->attempts()->orderBy('attempt_no')->get();
    expect($recovered->only(array_keys($identity)))->toBe($identity)
        ->and($recovered->overall_status)->toBe('succeeded')
        ->and($recovered->attempts)->toBe(3)
        ->and($recovered->retry_count)->toBe(1)
        ->and($recovered->max_attempts)->toBe(2)
        ->and($recovered->locked_by)->toBeNull()
        ->and($attempts->map->getAttributes()->take(2)->all())->toBe($failedAttempts->map->getAttributes()->all())
        ->and($attempts->pluck('attempt_no')->all())->toBe([1, 2, 3])
        ->and($attempts->pluck('status')->all())->toBe(['failed_retryable', 'failed_final', 'succeeded'])
        ->and($deadLetter->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_REPROCESSED)
        ->and($deadLetter->fresh()->reprocess_count)->toBe(1)
        ->and($recovered->events()->where('event_type', 'dead_letter_reprocessed')->count())->toBe(1);
});

test('successful and skipped incoming reprocess mark matching dead letters reprocessed', function (): void {
    $success = p06DlqIncomingMessage('p06-incoming-reprocess-success');
    $skipped = p06DlqIncomingMessage('p06-incoming-reprocess-skipped');
    $successDeadLetter = p06DlqRow($success, TalktoDeadLetterQueue::STATUS_REPROCESSING);
    $skippedDeadLetter = p06DlqRow($skipped, TalktoDeadLetterQueue::STATUS_REPROCESSING);

    (new ProcessIncomingTalktoMessage($success->id))->handle(new P06ResultResolver('succeeded'));
    (new ProcessIncomingTalktoMessage($skipped->id))->handle(new P06ResultResolver('skipped'));

    expect($successDeadLetter->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_REPROCESSED)
        ->and($skippedDeadLetter->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_REPROCESSED);
});

test('retryable and final incoming failures do not mark dead letter reprocessed', function (): void {
    $retryable = p06DlqIncomingMessage('p06-incoming-retryable-failure');
    $final = p06DlqIncomingMessage('p06-incoming-final-failure');
    $retryableDeadLetter = p06DlqRow($retryable, TalktoDeadLetterQueue::STATUS_REPROCESSING);
    $finalDeadLetter = p06DlqRow($final, TalktoDeadLetterQueue::STATUS_REPROCESSING);

    (new ProcessIncomingTalktoMessage($retryable->id))->handle(new P06ResultResolver('failed_retryable'));
    (new ProcessIncomingTalktoMessage($final->id))->handle(new P06ResultResolver('failed_final'));

    expect($retryableDeadLetter->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_REPROCESSING)
        ->and($finalDeadLetter->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_FAILED_REPROCESS);
});

test('dead letter reprocess command validates limit and failed dispatch does not stay reprocessing', function (): void {
    Queue::fake();
    $message = p06DlqOutgoingMessage('p06-dlq-dispatch-fails', [
        'overall_status' => 'failed_final',
        'transport_status' => 'failed_final',
    ]);
    $deadLetter = app(TalktoDeadLetterQueue::class)->store($message, 'Final failure.');

    expect(Artisan::call('talkto:dlq-reprocess', ['--limit' => 0]))->toBe(1)
        ->and(Artisan::output())->toContain('Invalid --limit');

    config(['talkto.jobs.send_message' => P06FailingSendJob::class]);

    expect(Artisan::call('talkto:dlq-reprocess', ['--limit' => 10]))->toBe(0)
        ->and(Artisan::output())->toContain('failed_dispatch=1');

    expect($deadLetter->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_FAILED_REPROCESS);
});

test('dead letter reprocess dry run remains read only', function (): void {
    Queue::fake();
    $message = p06DlqOutgoingMessage('p06-dlq-dry-run', [
        'overall_status' => 'failed_final',
        'transport_status' => 'failed_final',
    ]);
    $deadLetter = app(TalktoDeadLetterQueue::class)->store($message, 'Final failure.');

    expect(Artisan::call('talkto:dlq-reprocess', ['--dry-run' => true]))->toBe(0);

    Queue::assertNothingPushed();
    expect($deadLetter->fresh()->status)->toBe(TalktoDeadLetterQueue::STATUS_OPEN)
        ->and($deadLetter->fresh()->reprocess_count)->toBe(0);
});

function p06DlqOutgoingMessage(string $messageId, array $attributes = []): TalktoMessage
{
    $payload = $attributes['payload'] ?? ['id' => $messageId];

    return TalktoMessage::query()->create(array_merge([
        'message_id' => $messageId,
        'direction' => 'outgoing',
        'source_service' => 'testing',
        'target_service' => 'peer',
        'command' => 'domain.command',
        'payload' => $payload,
        'payload_hash' => app(TalktoPayloadHasher::class)->hash($payload),
        'schema_version' => 1,
        'source_action_status' => 'succeeded_assumed',
        'transport_status' => 'pending',
        'overall_status' => 'waiting_to_send',
        'attempts' => 0,
        'retry_count' => 0,
        'max_attempts' => 5,
    ], $attributes));
}

function p06DlqIncomingMessage(string $messageId, array $attributes = []): TalktoMessage
{
    $payload = $attributes['payload'] ?? ['id' => $messageId];

    return TalktoMessage::query()->create(array_merge([
        'message_id' => $messageId,
        'direction' => 'incoming',
        'source_service' => 'source',
        'target_service' => 'testing',
        'command' => 'domain.command',
        'payload' => $payload,
        'payload_hash' => app(TalktoPayloadHasher::class)->hash($payload),
        'schema_version' => 1,
        'destination_receive_status' => 'received',
        'destination_action_status' => 'queued',
        'overall_status' => 'queued',
        'attempts' => 0,
        'retry_count' => 0,
        'max_attempts' => 5,
        'received_at' => now(),
    ], $attributes));
}

function p06DlqRow(TalktoMessage $message, string $status, array $attributes = []): TalktoDeadLetter
{
    return TalktoDeadLetter::query()->create(array_merge([
        'talkto_message_id' => $message->id,
        'message_id' => $message->message_id,
        'direction' => $message->direction,
        'source' => $message->source_service,
        'target' => $message->target_service,
        'command' => $message->command,
        'payload' => $message->payload,
        'failure_reason' => 'Final failure.',
        'failed_status' => 'failed_final',
        'status' => $status,
        'reprocess_count' => $status === TalktoDeadLetterQueue::STATUS_REPROCESSING ? 1 : 0,
    ], $attributes));
}

class P06ResultResolver
{
    public function __construct(private readonly string $result) {}

    public function resolve(TalktoMessage $message): TalktoIncomingCommandHandler
    {
        return new P06ResultHandler($this->result);
    }
}

class P06ResultHandler implements TalktoIncomingCommandHandler
{
    public function __construct(private readonly string $result) {}

    public function handle(TalktoMessage $message): TalktoIncomingCommandResult
    {
        return match ($this->result) {
            'succeeded' => TalktoIncomingCommandResult::succeeded(['processed' => true]),
            'skipped' => TalktoIncomingCommandResult::skipped('Skipped.'),
            'failed_retryable' => TalktoIncomingCommandResult::failedRetryable('Temporary failure.'),
            default => TalktoIncomingCommandResult::failedFinal('Final failure.'),
        };
    }
}

class P06FailingSendJob extends SendTalktoMessage
{
    public static function dispatch(...$arguments): mixed
    {
        throw new RuntimeException('Dispatch failed.');
    }
}
