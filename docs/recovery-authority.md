# Integrate a host recovery authority

Controlled recovery requires an authority supplied by the consuming application. The authority links the authenticated operator to one original message and gives Talkto a durable one-time allowance. Read the [operator guide](controlled-recovery.md) for eligibility, request modes, and outcomes.

[JournalRecoveryAuthority.php](examples/recovery-authority/JournalRecoveryAuthority.php) implements `TalktoRecoveryAuthority` and its two incoming extensions, `TalktoIncomingRecoveryAuthority` and `TalktoIncomingExceptionRecoveryAuthority`. [RecoveryAuthorityBinding.php](examples/recovery-authority/RecoveryAuthorityBinding.php) connects that adapter to Laravel's active authenticated request or a trusted CLI runner. The application supplies the existing journal mapping, access policies, approval workflow, and authoritative business and fencing evidence.

## Map the existing operation journal

The example uses `operations_journal` as an illustrative name for storage the host already owns. Map the existing schema to the example's `id`, `service_name`, `message_id`, `event_type` and `meta` fields. Use a durable transactional store on the exact `Illuminate\Database\Connection` returned by the Talkto message model. On MySQL, the host journal also needs InnoDB. `talkto.database.connection` (`TALKTO_DB_CONNECTION`) selects the package connection. A second connection to the same database cannot participate in the claim transaction. Keep execution unavailable if the existing store cannot satisfy the following properties.

- The host has a stable canonical operation ID with an existing unique key and one durable slot for each enrolled original. The host enforces a single canonical row for the exact owning service, public message ID and direction. This example identifies that row by `event_type = talkto_operation_control` and uses the direction stored in structured `meta`. Two matching rows deny access.
- The original workflow associates that canonical operation with the exact original message. The trusted enrollment workflow uses `TalktoRecoveryIdentity::fromMessage($message)` on the persisted original to retain its opaque `fingerprint`. Treat the exact identity association, fingerprint and canonical key as immutable. `service_name` is the source service for an outgoing original and the destination service for an incoming original.
- The host's existing access controls restrict journal writes to its trusted enrollment, verification and approval processes. The journal, consumption and their reason references have a retention policy independent of Talkto's attempts, events, dead letters and messages. Keep the authoritative slot out of cache, session storage and Talkto's own prunable tables.

The adapter reads the following keys from the canonical row's protected `meta`. Each item illustrated as approved is written only after the corresponding host verification.

| Field | Required contents |
| --- | --- |
| `direction` and `fingerprint` | Exact `incoming` or `outgoing` value and the opaque fingerprint of the enrolled persisted original. |
| `approval` | Starts in `not_granted`. An authorized approval sets `state` to `approved`, `request_id` to the normalized approved UUID, `actor_id` and `actor_type` to the authenticated executor's assigned identity, `reason` to the exact approved reason, `reason_reference` to a unique audit UUID, `fence_epoch` to the verified worker fence generation, and `business_evidence_reference` to the reviewed business evidence UUID. For historical exception recovery, also set `handler_exception_reference` to the reviewed witness UUID. Approval has an empty `consumed_by`. |
| `business_evidence` | Exact category and verified finding, a Unix `review_expires_at` after which a new claim requires review, and an `evidence_reference` UUID pointing to the retained findings. |
| `worker_fence` | Positive integer `epoch`, `state = prior_workers_excluded` and an independent `evidence_reference` UUID for that exact original. |
| `handler_exception` | Where required, the exact integer `attempt_id` and `attempt_number`, `finding = exception_after_handler_entry` and an independent `evidence_reference` UUID. |

## Verify and approve before execution

1. Use the authenticated supervisor workflow to look up the host's canonical row and exact persisted original. Authorize the supervisor for that operation and eligible executor. A missing record or slot cannot authorize recovery. Create slot enrollment from the original business workflow and its trusted association. Missing or pruned Talkto history cannot recreate an unused slot.
2. Verify the category through authoritative business records. For `outgoing_transport` the adapter accepts independently verified non-acceptance with old work excluded (`original_not_accepted`) or verified peer business deduplication for the original (`peer_idempotency_verified`). For `callback_delivery` verify safe application of the original callback at the source (`source_callback_replay_verified`). For `incoming_handler` verify no prior business effect, durable scoped business idempotency, or safe reconciliation for another invocation (`no_business_effect_verified`, `business_idempotency_verified`, or `reconciliation_verified`). Set the finding only after the independent decision. An HTTP status, a SQL exception, elapsed time or an operator statement alone supplies insufficient evidence.
3. Verify previous workers and publishers have stopped or are fenced against business effects, result writes and publication. Persist the generation and retained evidence for the exact original. Keep older owners excluded through settlement of the controlled attempt. Fencing and business safety must remain valid across publication and execution, including delays after the claim commits. An approval review expiry limits new claims. Any timing constraint that could make a delayed execution unsafe must also be enforced by the existing systems admitting the business effect or delivery.
4. For a historical handler exception, preserve application telemetry from the actual handler entry and exception boundary. Correlate the independently witnessed failure to the exact original, persisted attempt primary key and attempt number. A resolution error before handler entry, an uncertain result write or missing independent evidence leaves this branch unavailable. Keep the original package history intact. Talkto also checks its own retained finalization evidence, and independently checks handler safety and worker exclusion.
5. In the host approval transaction, lock the canonical row and revalidate the original association, the existing `not_granted` slot, the evidence and fence. Transition it from `not_granted` to `approved` with a conditional write for that row and state. Issue a unique request UUID and reason reference through the host approval workflow. Keep each UUID bound to this approval across the entire journal, including consumed approvals. Bind both to that fingerprint, the exact reason and the intended executor identity and type. Commit the host approval before calling Talkto. Serialize approval, evidence updates, revocation and fence-generation changes on this same row. Use a new generation to invalidate a prior fence. If a host transaction needs both records, match Talkto's lock order and lock the Talkto message before the journal row.

Keep exact reason text in the access-controlled host audit store. The adapter validates it before returning the UUID reference. The host audit reader resolves that UUID after authorizing access to the same operation and validating the request UUID, actor, and fingerprint. Keep private reason text out of routine output and logs. The supplied reason code `handler_safety_verified` is an example of a package-recognized audit reason. The example stores references for both codes and custom reasons.

`mayInspect()` finds the exact host tuple before Talkto looks up a message. It checks the caller against the operation-specific permission, including the canonical ID. The adapter then binds execution to the fingerprint of the actual persisted Talkto row. During execution it uses locking reads for journal evidence. Its compare-and-set changes the exact approved slot to `consumed` and stores `consumed_by` and `consumed_at` on the same connection inside the package claim transaction. Talkto verifies the consumed state before it commits its required claim and audit writes. A pre-commit rollback rolls back the journal update as well. After commit, keep `consumed` terminal even if publication fails or the outcome is uncertain. Reusing the approved request shows consumption. A different UUID cannot match the original approval or create another allowance.

## Register the authority and authenticate the caller

Copy the two example classes into the application namespace. In your Laravel provider's `register()`, call `RecoveryAuthorityBinding::register($this->app, $journalTable, $trustedCliInvocation)` with the existing table name and trusted CLI claims resolver. The binding is transient and resolves identity at the time an authority method is called. It captures neither the current actor nor invocation credentials in the provider or a singleton. A host that exposes only web entry points can supply `static fn (Application $app): ?array => null` as the CLI resolver, with `Illuminate\Foundation\Application` imported.

Define the host Laravel Gates `inspectJournalRecovery` and `executeJournalRecovery`. Each receives the authenticated principal, service, canonical journal ID, public message ID and direction. Check operation-specific policy and current access using those exact inputs. The adapter requires both abilities to report execution eligibility. The host policy and authentication collaborators must use local, trusted evidence and complete promptly while the recovery transaction holds locks.

**Authenticated application PHP.** Call from the host's authenticated HTTP middleware and permission-checked workflow. Use the identifier from the authenticated guard user and the exact approved request details from the journal. The example supports a web `user` principal and a broker-authenticated `cli` principal. Hosts using PHP service principals supply their own authenticated, per-invocation credential resolver and policy.

```php
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;

// $approval is the host's lookup of this authenticated actor's approved operation.
$request = new TalktoRecoveryRequest(
    messageId: $approval['message_id'],
    direction: $approval['direction'],
    operatorId: (string) $http->user()->getAuthIdentifier(),
    operatorType: 'user',
    reason: $approval['reason'],
    requestId: $approval['request_id'],
);

$preview = app(TalktoRecoveryContract::class)->inspect($request);
// On explicit execution, reconstruct the same request from durable host approval.
// $result = app(TalktoRecoveryContract::class)->recover($request);
```

**Authenticated panel.** The panel uses its current Laravel session guard and passes the user's guard identifier and `user` type to the authority. Use the same identity mapping in approval. When enabling the panel and `talkto.panel.actions.recovery_enabled` (`TALKTO_PANEL_RECOVERY_ENABLED`), configure the independent message-specific `talkto.panel.actions.recovery_gate` (`TALKTO_PANEL_RECOVERY_GATE`, default `recoverTalktoMessage`) in addition to the normal panel authorization and both host Gates above. The recovery Gate receives the message ID and direction. The operator enters the existing approved UUID and exact reason for inspection. Panel confirmation carries that same request to execution.

**Trusted CLI.** Use the application's existing authenticated operations runner to establish the actor independently of command arguments. For example, a broker verifies a signed, short-lived invocation against its trusted issuer, audience, expiry and operation scope using the host's existing credentials. After authentication it resolves the actor through its account store and makes the verified claims available to the binding for the duration of this invocation. The binding independently compares those claims to the service, exact message, direction, request UUID, canonical journal ID and verified actor identifier. Scope access to the invocation and clear it when the invocation ends, including in long-running workers. The broker controls the exact command and mode. An inspection-only invocation must stay unavailable to callers able to run arbitrary Artisan commands with the same context. A standalone shell process without a verified runner context receives a denial. Pass the authenticated actor's opaque identifier as `--operator`. The runner supplies authentication independently of Artisan and the browser session.

Run the following command through that runner, with values from an approval for a `cli` actor. Prefer a non-sensitive approved reason code because command arguments may appear in shell history or process inspection tools.

```bash
php artisan talkto:recover-message original-message-id --direction=incoming --operator=recovery-operator --reason=handler_safety_verified --request-id=11111111-1111-4111-8111-111111111111 --dry-run --json
```

After a fresh eligible inspection, the operator can explicitly request a separate trusted invocation with `--execute` replacing `--dry-run` and the same approved UUID, reason and identity. Consult the [operator guide](controlled-recovery.md) for handling an uncertain result.
