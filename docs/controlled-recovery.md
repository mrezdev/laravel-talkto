# Controlled Message Recovery

Controlled Message Recovery lets an authorized operator act on one eligible terminal message after resolving the underlying failure. It uses the original persisted message and the ordinary delivery or handler path for that component. The message ID, frozen payload, and idempotency identity are preserved. The host application supplies approval and a durable one-time allowance.

Use **Retry now** for a message eligible under the [ordinary retry policy](recovery-monitoring-template.md). Use **DLQ reprocess** for a dead-letter record eligible under the ordinary DLQ workflow. Controlled recovery is a separate operation for a terminal case with an identifiable owner, enough evidence to establish safety, and a supported runtime. A dead-letter record is optional. A dead-letter record with conflicting reprocessing state prevents controlled recovery.

## Find the owner and original message

Use the exact persisted public message ID, including case, and its direction on the owning service. A business key, correlation ID, attempt ID, or the ID of a related message does not identify the target of a recovery request.

| Failure evidence | Where to inspect | Recovery category and prerequisites |
| --- | --- | --- |
| Terminal outgoing command delivery failure | Source service, original outgoing command ID, `outgoing` | `outgoing_transport`. Requires retained terminal HTTP failure evidence and independent evidence that repeat delivery is safe. |
| Explicit terminal result from an incoming handler | Destination service, original received command ID, `incoming` | `incoming_handler`. Requires a retained terminal handler result, a supported reliable runtime, and independent evidence that repeating business logic is safe. |
| Historical terminal exception thrown inside a reliable incoming handler | Destination service, original received command ID, `incoming` | `incoming_handler`. Requires finalized package evidence, an independent witness of the exact historical attempt, and proof of both business and worker safety. |
| Terminal delivery failure of an outgoing result callback | Service that produced the callback, the outgoing callback's own original ID, `outgoing` | `callback_delivery`. Requires retained terminal HTTP failure evidence, an identifiable original callback, and independent evidence that repeat callback delivery is safe. |
| Source already has a destination failure result | Inspect the destination's original incoming command | The source reports `destination_owns_failure`. Follow the incoming handler criteria on the destination. |
| Missing attempt evidence, live work, or a protected uncertain outcome | Service that owns that component, exact original ID | Resolve ownership or investigate and reconcile the outcome. The recovery request does not make that state executable. |

Every executable lane requires a host authority, an available allowance, independently established prior-worker safety, and compatible storage and routing. The ordinary supported recovery job runs on a **native Laravel synchronous queue connection**. You can select an existing native sync connection with the optional PHP config key `talkto.recovery.queue_connection`. When it is absent the package looks for a configured native sync connection. Leave your ordinary Laravel queue default unchanged. Ordinary database queues, including scheduled `queue:work`, and compatible Redis queues can coexist with native synchronous recovery.

Incoming recovery additionally requires [reliable automatic result callbacks](reliable-callbacks.md), the existing durable dispatch ledger, and compatible package jobs, storage, and callback routing. The result callback can be queued for ordinary durable publication even when the original recovery job runs synchronously. Legacy incoming execution, asynchronous controlled recovery, and incompatible custom adapters are unsupported. Calling either interface inside an open transaction on the message connection is denied.

## Supply host approval and safety evidence

The [Recovery Authority integration guide](recovery-authority.md) shows how to bind a trusted host implementation of `Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority`. The authority authenticates the real operator through host-controlled credentials, checks permission for the exact service and message, and validates that the approved request binds the original identity, direction, actor, and exact reason. A panel session or a CLI operator argument is only part of this check.

The allowance comes from an existing host workflow and is durable in a transactional store on the message connection. Read-only inspection never reserves an allowance. During execution the package rechecks the request and claims the message together with consuming the allowance on that connection. A consumed allowance stays consumed even when execution fails, publication is known to have failed after the claim, or the final outcome is uncertain. Reconcile the original operation and retain the allowance record.

Establish both safety decisions independently:

- **Business or delivery safety.** For HTTP delivery, verify the peer's authoritative state or its ability to deduplicate the exact message and side effects. For a handler, reconcile the authoritative business record and downstream effects, establish that no side effect committed or that the exact operation is durably idempotent, and correct the underlying failure. An HTTP status, exception class, failed Talkto status, or elapsed time does not prove this.
- **Prior-worker safety.** Verify that earlier workers, scheduled runs, and publishers able to touch this message have finished, stopped, or are fenced. Include delayed or reserved jobs and processes using older package code. A quiet dashboard or an old timestamp does not establish this.

### Historical handler exceptions

Some historical failures were recorded after an exception and could originate before the handler entered. The host must implement `TalktoIncomingExceptionRecoveryAuthority` and independently confirm that the exact recorded attempt entered and threw inside the intended handler. Suitable evidence comes from a trusted application witness correlated to the original identity, exact attempt row ID, and attempt number. The retained Talkto evidence must also show a matching finalized reliable attempt. A SQL exception class, SQL text, screenshot, or message ID alone cannot distinguish a handler failure from a resolver failure or establish whether side effects committed. Use the separate handler safety and prior-worker checks for this case too.

Use one of the recognized audit reason codes when it matches the approval:

- `peer_delivery_reconciled`
- `peer_idempotency_verified`
- `callback_delivery_reconciled`
- `handler_safety_verified`

A custom reason must exactly match the approved reason and have an existing durable, retrievable reference bound to that approval. Keep the underlying case notes in the host's protected store.

## Inspect and execute from PHP

Laravel resolves `Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract` from the service container. Its methods are `inspect(TalktoRecoveryRequest $request): TalktoRecoveryResultData` and `recover(TalktoRecoveryRequest $request): TalktoRecoveryResultData`. The result type is `Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData`.

```php
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;

$recovery = app(TalktoRecoveryContract::class);

$request = new TalktoRecoveryRequest(
    messageId: $originalMessageId,
    direction: 'incoming',
    operatorId: $authenticatedOperatorReference,
    operatorType: 'user',
    reason: 'handler_safety_verified',
    requestId: $existingApprovalUuid,
);

$inspection = $recovery->inspect($request);

// In the separate, host-authorized execution step after operator confirmation.
if ($inspection->isEligible() && $operatorConfirmedExactRequest) {
    $outcome = $recovery->recover($request);
}
```

The example assumes the host obtained the exact public ID and approval UUID from its existing case and approval workflow, and the opaque operator reference from the authenticated principal. The host supplies the operator confirmation for the same request in the execution step. Valid operator types are `user`, `service`, and `cli`. Invalid request fields throw `InvalidArgumentException`. The constructor normalizes UUID case and preserves the reason. Creating the request or getting an eligible inspection grants no execution permission. Eligibility, authorization, and safety are checked again on execution.

## Inspect and execute from Artisan

Run on the owning application under a host-authenticated CLI identity. `--operator` is an opaque label the host must verify against trusted CLI identity, such as an authorized job credential or a restricted operator workflow. Replace `MESSAGE_ID` and `APPROVAL_UUID` with the original public ID and existing host approval UUID.

```bash
php artisan talkto:recover-message MESSAGE_ID --direction=incoming --operator=operator-12 --reason=handler_safety_verified --request-id=APPROVAL_UUID --dry-run
php artisan talkto:recover-message MESSAGE_ID --direction=incoming --operator=operator-12 --reason=handler_safety_verified --request-id=APPROVAL_UUID --execute
```

Inspection is the default. Choose `--dry-run` or `--execute`; passing both is invalid. Add `--json` to get a structured document. Invalid input has `operation`, `status=invalid_input`, `reason`, and `message`. Your shell history and process list may contain argument values. Prefer an approved non-sensitive reason code and retain detailed reasons in the host approval store.

| Exit code | Meaning |
| --- | --- |
| `0` | Inspection found the request eligible, or a controlled execution completed. Read its reason to learn what completed. |
| `1` | The request was denied, the handler failure is known, or dispatch definitively failed. |
| `2` | Input was invalid, including conflicting mode switches. |
| `3` | The outcome needs investigation, including situations where the command cannot establish the execution outcome. |

## Use the optional administration panel

On a host with the panel enabled, opt in separately:

```dotenv
TALKTO_PANEL_RECOVERY_ENABLED=true
TALKTO_PANEL_RECOVERY_GATE=recoverTalktoMessage
```

The corresponding settings are `talkto.panel.actions.recovery_enabled` and `talkto.panel.actions.recovery_gate`. Recovery is disabled by default. The [panel configuration and Gate example](panel.md#controlled-message-recovery) shows how to restrict recovery by authenticated operator, service, message ID, and direction. All requests need a web session and CSRF protection, including JSON requests. The independent host authority and pre-existing approval still apply.

1. On the owning service, open the original failed message and select **Recover message**. The link identifies a candidate, and inspection determines eligibility.
2. Enter the existing approval UUID and select its approved reason code or enter the exact approved custom reason. Select **Inspect recovery**.
3. Review the authorized result, the original message identity, and the approval details. An eligible inspection offers a separate confirmation, valid for five minutes. The encrypted confirmation binds the operator, session, service, exact message ID, direction, approval UUID, and reason. The confirmation page can identify the selected code or show a privacy-safe reference for an approved custom reason.
4. Confirm once and review the resulting transport and destination evidence. Execution is synchronous. If the connection drops or the browser times out, the action or its business effects may already have completed. Investigate using the same case and approval.

Duplicate submissions are subject to the same durable one-time allowance. The authorized panel can show up to 20 retained events for the exact request, operator, and message. It cannot replace the host approval record. Use PHP or CLI if the public ID contains characters that cannot be represented safely in a panel URL path. No frontend package is required. For published views, merge the recovery link or templates into your existing overrides when needed.

## Read the result and reconcile uncertainty

`isEligible()` identifies a read-only eligible inspection, `isDenied()` identifies a denial, `isCompleted()` identifies a completed controlled action, and `requiresInvestigation()` identifies an uncertain execution. Use `toArray()` or CLI JSON to distinguish these fields:

| Fields | How to read them |
| --- | --- |
| `operation`, `status`, `eligible` | Operation is `inspect` or `recover`. Status is `eligible`, `denied`, `completed`, `failed`, `dispatch_failed`, or `investigation_required`. The `eligible` field concerns inspection or a definite denial. |
| `reason`, `category`, `action` | Machine-readable outcome, failed component, and suggested action when available. |
| `snapshot` | Direction and overall, transport, destination receive, and destination action statuses at eligibility evaluation, before execution. |
| `allowance_consumed` | Known consumption of the host approval. Check the durable host record if this field is unavailable. |
| `transport_outcome`, `http_status`, `transport_response_received` | Available transport outcome and HTTP response evidence. |
| `destination_outcome`, `destination_status` | Available handler or verified destination-result evidence. |

`null` means the field is unavailable or does not apply. In particular:

- `completed / transport_completed` reports completed delivery of the original command or callback. An accepted HTTP delivery is evidence about transport. Check the corresponding signed result and the receiving service's authoritative business state to establish business success or callback side effects.
- `completed / handler_completed` reports successful handler finalization on the destination. Verify the separate queued result callback and its acceptance on the source.
- `completed / handler_skipped` reports an explicit skip. Use the host workflow to interpret the skip before proceeding.
- `completed / destination_result_confirmed` reports a matching verified successful destination result reconciled by Talkto.
- `destination_failure_reported` is destination evidence, and may describe an earlier delivery. An accepted HTTP response together with a destination failure can still leave the current business outcome unresolved. A matching signed successful result can settle an eligible protected outgoing case through the normal callback receiver.
- `failed / handler_failed` is a known terminal handler failure. `dispatch_failed / not_published` means the recovery job was not published. Both report consumption of the allowance. Neither grants another execution.
- `investigation_required` means authoritative evidence is incomplete. A worker or peer may already have performed the business operation, even with a timeout, lost response, or apparent error. Verify the approval's consumption, inspect both sides' existing traces and audit evidence, and reconcile authoritative business state before further action. Only use supported trusted reconciliation for protected operations. See [reason codes and operator actions](troubleshooting.md#controlled-message-recovery).

Pruning can remove panel history and attempt evidence once it is eligible for retention cleanup. Missing historical evidence can make a later inspection ineligible. Keep your durable approval and its consumption history independently of package retention. The request UUID remains spent after pruning. Preserve protected state and use the [rollout and rollback guidance](upgrading.md#controlled-message-recovery) if investigation is still open.

## Operator examples

| Case | Owner, exact original public ID, and category | Approval evidence and outcome |
| --- | --- | --- |
| A destination handler returned a terminal error after an application rule was misconfigured | Destination, received command `cmd-101`, `incoming_handler` | After fixing the rule, obtain the exact host approval. Verify the retained explicit failure, business state and side effects, and that prior workers cannot act. `handler_completed` means the handler finalized successfully. Verify callback delivery separately. Investigate if the application cannot establish the prior outcome. |
| The source's command request failed with a terminal HTTP error | Source, outgoing command `cmd-102`, `outgoing_transport` | Reconcile the peer's receipt and business state or prove durable deduplication for that exact command. Fix the delivery fault and approve the repeat with evidence that no prior worker can act. Transport completion establishes delivery evidence. Investigate missing delivery proof or conflicting peer state. |
| The destination succeeded, but its result callback delivery failed | Callback-producing destination, outgoing callback `cb-103`, `callback_delivery` | Approve repeat delivery against the callback ID after reconciling the recipient or verifying callback idempotency and isolating old workers. Transport completion concerns the callback. Reconcile its application at the source if acceptance or its effects are uncertain. |
| A reliable destination handler previously threw a SQL exception and finalized as a terminal failure | Destination, original incoming command `cmd-104`, `incoming_handler` | Match the retained finalized attempt with a trusted application witness of handler entry and the throw at the exact attempt ID and number. Fix the SQL fault, reconcile commits and side effects, fence prior workers, and approve that case. Handler completion shows the handler finalized. Investigate if the witness or business proof is missing. |
| A crash left the previous handler outcome unknown | Destination, original incoming command `cmd-105`, incoming handler case | An approval alone cannot replace business evidence. Inspect the database of record and downstream effects, check worker ownership, and reconcile any actual result. A protected unknown remains an investigation case. |
| A callback approval was consumed but the operator lost the browser response | Callback-producing service, outgoing callback `cb-106`, `callback_delivery` | Consult the original approval and retained traces and check the receiving source. `recovery_allowance_consumed` establishes consumption. The actual effect comes from verified delivery and business evidence. Continue investigation if either is unresolved. |

## Adopt in production

Ordinary Talkto installations can keep their current schemas, published configuration, queues, and scheduler. The feature introduces no new package migration. Hosts that enable recovery must already have suitable transactional allowance storage and any existing features required for their lane, including reliable callback storage for incoming recovery.

Upgrade and verify ordinary processing first, deploy compatible code to relevant workers and publishers, then test an isolated eligible case with the trusted authority. Verify read-only inspection, the controlled result, and genuine result reconciliation before offering panel access. Follow the [upgrade checklist and rollback limits](upgrading.md#controlled-message-recovery) and the [production readiness checks](production-readiness.md#controlled-recovery-readiness).
