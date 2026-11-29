<?php

namespace Mrezdev\LaravelTalkto\Services;

use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Throwable;

/** Default implementation of the public controlled recovery contract. */
final class TalktoRecovery implements TalktoRecoveryContract
{
    /** @internal Resolve TalktoRecoveryContract from the container. */
    public function __construct(private readonly TalktoMessageRecoveryService $engine) {}

    public function inspect(TalktoRecoveryRequest $request): TalktoRecoveryResultData
    {
        return TalktoRecoveryResultData::fromEngineResult('inspect', $this->engine->inspect($request));
    }

    public function recover(TalktoRecoveryRequest $request): TalktoRecoveryResultData
    {
        try {
            $result = $this->engine->recover($request);
        } catch (Throwable) {
            // An unexpected exception may have followed an allowance commit or execution.
            $result = ['status' => 'investigation_required', 'reason' => 'recovery_execution_unknown'];
        }

        return TalktoRecoveryResultData::fromEngineResult('recover', $result);
    }
}
