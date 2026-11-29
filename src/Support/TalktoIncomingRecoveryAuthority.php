<?php

namespace Mrezdev\LaravelTalkto\Support;

/** Optional authority extension for controlled recovery of an incoming handler. */
interface TalktoIncomingRecoveryAuthority extends TalktoRecoveryAuthority
{
    /** Establish independently that repeating the exact business operation is safe. */
    public function canRepeatHandling(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool;
}
