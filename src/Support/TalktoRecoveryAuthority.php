<?php

namespace Mrezdev\LaravelTalkto\Support;

use Illuminate\Database\Connection;

/**
 * Trusted host integration for controlled recovery.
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
    /** Return the same database connection instance used by the original message. */
    public function connection(): Connection;

    /** Authenticate the actual actor and decide disclosure before the engine looks up the message. */
    public function mayInspect(TalktoRecoveryRequest $request, string $service): bool;

    /** Authorize this actor and recovery request for the exact persisted identity. */
    public function authorize(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool;

    /** Establish independent evidence that the original delivery can safely be repeated. */
    public function canRepeatDelivery(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, string $category): bool;

    /** Independently verify that prior workers have stopped or are safely fenced. */
    public function priorWorkersStopped(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity): bool;

    /** Read the durable enrollment, taking its lock in the engine transaction when requested. */
    public function allowance(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, bool $lock): ?TalktoRecoveryAllowance;

    /** Persist one-time consumption in the engine's existing transaction. */
    public function consume(TalktoRecoveryRequest $request, TalktoRecoveryIdentity $identity, TalktoRecoveryAllowance $allowance): bool;
}
