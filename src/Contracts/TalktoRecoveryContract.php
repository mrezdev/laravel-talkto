<?php

namespace Mrezdev\LaravelTalkto\Contracts;

use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;

interface TalktoRecoveryContract
{
    /** Inspect without reserving an allowance or executing recovery. */
    public function inspect(TalktoRecoveryRequest $request): TalktoRecoveryResultData;

    /** Revalidate and execute one approved controlled recovery request. */
    public function recover(TalktoRecoveryRequest $request): TalktoRecoveryResultData;
}
