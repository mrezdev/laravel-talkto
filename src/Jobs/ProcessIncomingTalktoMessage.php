<?php

namespace Mrezdev\LaravelTalkto\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Pipelines\ProcessIncomingTalktoMessagePipeline;
use Mrezdev\LaravelTalkto\Services\TalktoCurrentServiceGuard;
use Mrezdev\LaravelTalkto\Services\TalktoRetryPolicy;
use Mrezdev\LaravelTalkto\Support\TalktoModelResolver;

/**
 * @internal Queue job used by the package receive pipeline.
 */
class ProcessIncomingTalktoMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** @var array{claim_id: string, fingerprint: string, runtime: string}|null */
    private ?array $controlledRecovery = null;

    public function __construct(public int $talktoMessageId) {}

    public static function forControlledRecovery(int $id, string $claimId, string $fingerprint, string $runtime): self
    {
        $job = new self($id);
        $job->controlledRecovery = ['claim_id' => $claimId, 'fingerprint' => $fingerprint, 'runtime' => $runtime];

        return $job;
    }

    public function handle(mixed $resolver = null, ?TalktoRetryPolicy $retryPolicy = null): void
    {
        if ($this->controlledRecovery !== null) {
            $pipeline = app(ProcessIncomingTalktoMessagePipeline::class);
            $retryPolicy ??= app(TalktoRetryPolicy::class);
            if ($pipeline::class === ProcessIncomingTalktoMessagePipeline::class && $retryPolicy::class === TalktoRetryPolicy::class) {
                $pipeline->processControlledRecovery($this->talktoMessageId, $retryPolicy, $this->controlledRecovery);
            }

            return;
        }

        $message = $this->findMessage();
        $guard = app(TalktoCurrentServiceGuard::class);

        if ($message instanceof TalktoMessage && ! $guard->allowsIncomingProcessing($message)) {
            Log::warning('Talkto incoming job skipped because message belongs to another service.', $guard->logContext($message, static::class));

            return;
        }

        app(ProcessIncomingTalktoMessagePipeline::class)->process($this->talktoMessageId, $resolver, $retryPolicy);
    }

    private function findMessage(): ?TalktoMessage
    {
        $class = app(TalktoModelResolver::class)->message();
        $model = new $class;

        if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            return null;
        }

        $message = $class::query()->whereKey($this->talktoMessageId)->first();

        return $message instanceof TalktoMessage ? $message : null;
    }
}
