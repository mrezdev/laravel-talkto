<?php

namespace Mrezdev\LaravelTalkto\Support;

/**
 * @internal Optional authority for replaying an exact incoming business operation.
 */
interface TalktoIncomingRecoveryAuthority extends TalktoRecoveryAuthority
{
    public function canRepeatHandling(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool;
}
