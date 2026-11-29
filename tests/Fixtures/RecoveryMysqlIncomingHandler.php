<?php

namespace Mrezdev\LaravelTalkto\Tests\Fixtures;

use Closure;
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;

final class RecoveryMysqlIncomingHandler implements TalktoIncomingCommandHandler
{
    public static bool $corrected = false;

    public static int $calls = 0;

    public static ?Closure $beforeResult = null;

    public function handle(TalktoMessage $message): TalktoIncomingCommandResult
    {
        self::$calls++;

        if (self::$beforeResult !== null) {
            (self::$beforeResult)($message);
        }

        if (! self::$corrected) {
            $message->getConnection()->select('SELECT unavailable_test_column FROM jobs');
        }

        return TalktoIncomingCommandResult::succeeded(['handled' => true]);
    }

    public static function configuration(): array
    {
        return [
            'queue.default' => 'database',
            'queue.connections.database' => ['driver' => 'database', 'connection' => 'recovery_mysql', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
            'talkto.callbacks.reliable.enabled' => true,
            'talkto.dispatch_intents.enabled' => true,
            'talkto.retry.incoming_enabled' => true,
            'talkto.incoming.handlers' => ['domain.command' => self::class],
        ];
    }
}
