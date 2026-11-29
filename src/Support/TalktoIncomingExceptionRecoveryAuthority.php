<?php

namespace Mrezdev\LaravelTalkto\Support;

/** Optional authority extension for controlled recovery after a historical incoming exception. */
interface TalktoIncomingExceptionRecoveryAuthority extends TalktoIncomingRecoveryAuthority
{
    /**
     * Verify from independent durable evidence that this exact attempt entered
     * the handler and threw there. Package failure records alone cannot prove it.
     */
    public function recordedHandlerException(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, int $attemptId, int $attemptNumber): bool;
}
