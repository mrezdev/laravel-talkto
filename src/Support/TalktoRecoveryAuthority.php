<?php

namespace Mrezdev\LaravelTalkto\Support;

use Illuminate\Database\Connection;

/**
 * @internal Optional trusted host integration for controlled recovery.
 *
 * Decisions must be local and read-only. The allowance must belong to the exact
 * identity and retain its consumed state independently of package pruning.
 * Locking reads and consumption must use the supplied connection in the caller's
 * transaction. The host must enforce unique request use and never re-enroll
 * from missing evidence. Operator references must be opaque and safe to audit.
 * A reason reference must identify an existing durable approval containing the
 * full reason and bound to this request, actor, and exact message identity.
 * It must remain retrievable by authorized operators after consumption.
 */
interface TalktoRecoveryAuthority
{
    public function connection(): Connection;

    public function mayInspect(TalktoRecoveryRequest $request, string $service): bool;

    public function authorize(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool;

    public function canRepeatDelivery(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, string $category): bool;

    public function priorWorkersStopped(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool;

    public function allowance(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, bool $lock): ?TalktoRecoveryAllowance;

    public function consume(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, TalktoRecoveryAllowance $allowance): bool;
}
