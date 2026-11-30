# Public API

This page defines the supported public surface for `mrezdev/laravel-talkto`.
Host applications may depend on the surfaces listed here. Code marked
`@internal`, implementation classes behind these contracts, and undocumented
helper details may change as the package evolves.

## Public API policy

Laravel Talkto keeps its public API small and explicit. A class, interface,
command, config key, publish tag, route behavior, or data object is public when
it is documented on this page or in the task-focused public docs linked from the
documentation map.

Public APIs should remain source-compatible where practical. Additive options,
new nullable fields, new commands, new config keys, and new data-object fields
may be introduced without breaking existing consumers.

## Versioning expectations while pre-1.0

The package is still pre-1.0. Documented public API changes will be called out in
the changelog and, when needed, upgrade notes. Internal code can change without a
dedicated deprecation path before 1.0.

Security defaults are intentionally conservative for new installs: signatures use
v2 by default, new installs accept v2 only, and v2 nonces are required by default.
v1 is legacy/manual opt-in only.

## Supported public surfaces

Supported public surfaces are:

- Composer package name: `mrezdev/laravel-talkto`.
- Installation command: `composer require mrezdev/laravel-talkto`.
- Service provider auto-discovery through `Mrezdev\LaravelTalkto\LaravelTalktoServiceProvider`.
- Publish tags listed below.
- Config keys listed below.
- Artisan commands listed below.
- Contracts, data objects, result objects, services, factories, builders, models,
  events-as-records, and exceptions listed below.

## Installation and provider

Laravel discovers `Mrezdev\LaravelTalkto\LaravelTalktoServiceProvider` through
Composer package discovery. Applications can still register the provider
manually if package discovery is disabled.

The provider is public as the package entry point. Its internal registration
order and container wiring are not public extension points.

## Publish tags

The supported publish tags are:

- `laravel-talkto-config`
- `talkto-config`
- `laravel-talkto-migrations`
- `talkto-migrations`
- `talkto-panel-views`

## Configuration keys

The supported top-level config keys under `talkto` are:

- `service`
- `aliases`
- `models`
- `database`
- `storage`
- `security`
- `http`
- `callbacks`
- `migrations`
- `routes`
- `jobs`
- `builders`
- `retry`
- `dead_letter`
- `observability`
- `recovery`
- `retention`
- `panel`
- `outgoing`
- `incoming`

Important supported subkeys include:

- `talkto.security.require_signature`
- `talkto.security.signature_version` (`TALKTO_SIGNATURE_VERSION=v2` by default)
- `talkto.security.accept_versions` (`TALKTO_ACCEPT_SIGNATURE_VERSIONS=v2` by default)
- `talkto.security.timestamp_tolerance_seconds`
- `talkto.security.require_timestamp`
- `talkto.security.algorithm`
- `talkto.security.replay_protection.enabled`
- `talkto.security.replay_protection.use_message_id`
- `talkto.security.replay_protection.require_nonce_for_v2` (`TALKTO_REQUIRE_V2_NONCE=true` by default)
- `talkto.security.nonce_header`
- `talkto.security.signature_version_header`
- `talkto.security.redacted_keys`
- `talkto.routes.enabled`
- `talkto.routes.prefix`
- `talkto.routes.middleware`
- `talkto.routes.rate_limit.*`
- `talkto.routes.receive_uri`
- `talkto.routes.receive_name`
- `talkto.routes.callback_uri`
- `talkto.routes.callback_name`
- `talkto.callbacks.enabled`
- `talkto.callbacks.auto_dispatch`
- `talkto.callbacks.command`
- `talkto.callbacks.endpoint`
- `talkto.callbacks.timeout_seconds`
- `talkto.http.verify_ssl`
- `talkto.http.ca_bundle`
- `talkto.database.connection`
- `talkto.database.tables.messages`
- `talkto.database.tables.attempts`
- `talkto.database.tables.events`
- `talkto.database.tables.dead_letters`
- `talkto.database.tables.nonces`
- `talkto.models.message`
- `talkto.models.attempt`
- `talkto.models.event`
- `talkto.models.dead_letter`
- `talkto.models.nonce`
- `talkto.jobs.send_message`
- `talkto.jobs.process_incoming`
- `talkto.builders.flow`
- `talkto.retry.*`
- `talkto.dead_letter.*`
- `talkto.observability.*`
- `talkto.recovery.stale_after_minutes`
- `talkto.recovery.queue_connection` (optional native synchronous recovery connection)
- `talkto.retention.*`
- `talkto.panel.*`
- `talkto.incoming.handlers`
- `talkto.incoming.unknown_command_strategy`
- `talkto.incoming.<source>.allowed_commands`
- `talkto.incoming.<source>.allow_all_commands`
- `talkto.incoming.<source>.secret`
- `talkto.outgoing.<target>.verify_ssl`
- `talkto.outgoing.<target>.ca_bundle`
- `talkto.outgoing.<target>.*`

## Artisan commands

The supported command names and public options are:

- `talkto:make-incoming {service} {talktoCommand} {--force} {--dry-run} {--base-path=} {--base-namespace=}`
- `talkto:make-integration {service} {talktoCommand} {--outgoing} {--incoming} {--transactional} {--force} {--dry-run} {--base-path=} {--base-namespace=}`
- `talkto:make-outgoing {service} {talktoCommand} {--force} {--dry-run} {--transactional} {--base-path=} {--base-namespace=}`
- `talkto:retry-failed {--direction=} {--limit=} {--dry-run}`
- `talkto:dlq-reprocess {--id=} {--message-id=} {--direction=} {--limit=} {--dry-run} {--force}`
- `talkto:repair-payload-hash {message_id} {--confirm} {--reason=}`
- `talkto:report {--hours=} {--from=} {--to=} {--json} {--direction=} {--limit=}`
- `talkto:trace {message_id?} {--correlation=} {--json} {--limit=} {--payload}`
- `talkto:security-audit {--json} {--fail-on=}`
- `talkto:audit-security {--json}`
- `talkto:doctor {--json}`
- `talkto:prune {--type=} {--older-than=} {--dry-run} {--limit=}`
- `talkto:recover-stale {--dry-run} {--direction=} {--older-than=} {--limit=}`
- `talkto:recover-message {message_id} {--direction=} {--operator=} {--reason=} {--request-id=} {--dry-run} {--execute} {--json}`

Command output formatting may gain new fields or clearer wording. Scripts should
prefer `--json` where available.

`talkto:doctor` is a read-only local installation/configuration readiness check.
It does not contact peers, create messages, dispatch jobs, execute migrations, or
repair configuration. PASS, WARN, FAIL, and INFO are rendered in human output;
JSON uses lowercase statuses. One or more FAIL checks cause exit `1`; otherwise
the command exits `0`, including warnings-only results. The JSON top-level keys
are `status` (`ready` or `not_ready`), `summary` (`pass`, `warn`, `fail`, `info`
counts), and `checks` (records with `category`, `key`, `status`, `label`, `value`,
and nullable `message`). Doctor implementation classes are internal. See
[Doctor](doctor.md) for exact checks and scope. `talkto:security-audit` remains
the detailed security posture command.

## Public contracts

- `Mrezdev\LaravelTalkto\Contracts\CommandHandlerContract`
- `Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler`
- `Mrezdev\LaravelTalkto\Contracts\IncomingCommandResultContract`
- `Mrezdev\LaravelTalkto\Contracts\SourceActionContract`
- `Mrezdev\LaravelTalkto\Contracts\TalktoHttpClient`
- `Mrezdev\LaravelTalkto\Contracts\TalktoHttpClientWithOptions`
- `Mrezdev\LaravelTalkto\Contracts\TalktoIncomingHandlerRegistryContract`
- `Mrezdev\LaravelTalkto\Contracts\TalktoOutgoingTargetRegistryContract`
- `Mrezdev\LaravelTalkto\Contracts\ResultCallbackSenderContract`
- `Mrezdev\LaravelTalkto\Contracts\ResultCallbackReceiverContract`
- `Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract`

`IncomingCommandResultContract` exposes `isSucceeded()`, `isRetryable()`,
`isSkipped()`, `errorClass()`, `errorMessage()`, `result()`, and `meta()`.

`ResultCallbackSenderContract::sendResult()` is public and supported. The default
implementation queues durable callback delivery instead of performing immediate
callback HTTP delivery. Its return shape may include `sent=false`,
`queued=true`, `message_id`, `callback_message_id`, `callback_message_db_id`,
`original_message_id`, `target`, and `command`. Existing options such as
`callback_message_id` remain supported.

`TalktoHttpClient` remains the backward-compatible base transport contract.
Custom clients that want package-provided HTTP options such as SSL verification
and CA bundle settings should implement `TalktoHttpClientWithOptions`.

## Public DTOs, result objects, and data objects

- `Mrezdev\LaravelTalkto\Data\TalktoEnvelopeData`
- `Mrezdev\LaravelTalkto\Data\TalktoHttpResponse`
- `Mrezdev\LaravelTalkto\Data\TalktoIncomingCommandResultData`
- `Mrezdev\LaravelTalkto\Data\TalktoResultCallbackData`
- `Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData`
- `Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult`
- `Mrezdev\LaravelTalkto\Support\TalktoMetricsSnapshot`
- `Mrezdev\LaravelTalkto\Support\TalktoRetryDecision`
- `Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest`
- `Mrezdev\LaravelTalkto\Support\TalktoRecoveryIdentity`
- `Mrezdev\LaravelTalkto\Support\TalktoRecoveryAllowance`
- `Mrezdev\LaravelTalkto\Support\TalktoSecurityAuditSnapshot`
- `Mrezdev\LaravelTalkto\Support\TalktoSecurityFinding`
- `Mrezdev\LaravelTalkto\Support\TalktoTraceSnapshot`

These objects provide stable names and stable existing keys. New keys may be
added over time.

## Public factories, builders, and services

- `Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory`
- `Mrezdev\LaravelTalkto\Services\TalktoFlowFactory`
- `Mrezdev\LaravelTalkto\Services\TalktoFlowBuilder`
- `Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult`
- `Mrezdev\LaravelTalkto\Services\TalktoIncomingHandlerRegistry`
- `Mrezdev\LaravelTalkto\Services\TalktoOutgoingTargetRegistry`
- `Mrezdev\LaravelTalkto\Services\TalktoOutgoingTarget`
- `Mrezdev\LaravelTalkto\Services\TalktoMetricsCollector`
- `Mrezdev\LaravelTalkto\Services\TalktoHealthChecker`
- `Mrezdev\LaravelTalkto\Services\TalktoTraceReporter`
- `Mrezdev\LaravelTalkto\Services\TalktoSecurityAuditor`
- `Mrezdev\LaravelTalkto\Support\TalktoSecurityRedactor`
- `Mrezdev\LaravelTalkto\Services\TalktoPayloadHasher`
- `Mrezdev\LaravelTalkto\Services\TalktoSigner`
- `Mrezdev\LaravelTalkto\Services\TalktoRetryPolicy`
- `Mrezdev\LaravelTalkto\Services\TalktoDeadLetterQueue`
- `Mrezdev\LaravelTalkto\Services\TalktoRecovery`, the default recovery contract implementation

`TalktoPayloadHasher` and `TalktoSigner` are advanced security utilities for
diagnostics and custom tests. Normal applications should let the package build,
hash, sign, and verify envelopes through documented send/receive flows.

`TalktoDeadLetterQueue` exposes DLQ lifecycle helpers such as
`markReprocessedForMessage()`, `markFailedReprocess()`, and `markIgnored()`.

## Controlled message recovery

See [Controlled Message Recovery](controlled-recovery.md) for the support matrix, owner selection, and examples. The [Recovery Authority integration guide](recovery-authority.md) documents the host implementation and transactional allowance.

Inject `Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract`. Its
`inspect(TalktoRecoveryRequest $request): TalktoRecoveryResultData` method reads
eligibility. Its `recover(TalktoRecoveryRequest $request): TalktoRecoveryResultData`
method revalidates and requests one controlled execution of the original message.

```php
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;

// In a service with TalktoRecoveryContract $recovery injected.
$request = new TalktoRecoveryRequest(
    messageId: $originalMessageId,
    direction: 'incoming',
    operatorId: $authenticatedOperatorReference,
    operatorType: 'user',
    reason: 'handler_safety_verified',
    requestId: $existingApprovalUuid,
);

$inspection = $recovery->inspect($request);
```

The request constructor throws `InvalidArgumentException` for invalid input.
It normalizes UUID case and preserves the reason. Constructing a request and
receiving an eligible inspection neither authorize nor reserve execution.
Call `recover($request)` only in the application's authorized recovery workflow.

Recovery requires an explicitly bound host `Support\TalktoRecoveryAuthority`.
It authenticates the actual principal, authorizes the exact request and
message, verifies delivery safety and prior-worker safety independently,
and manages a durable one-time allowance on the same transactional connection
as the message. Keep consumed allowances independently of package pruning.
`TalktoIncomingRecoveryAuthority` adds the separate handler safety decision.
`TalktoIncomingExceptionRecoveryAuthority` also requires independent evidence
that the exact historical attempt entered and threw inside the handler.
For trusted enrollment, `TalktoRecoveryIdentity::fromMessage()` derives an
opaque identity from the original persisted model. The engine derives its own
identity for authorization. `TalktoRecoveryAllowance` carries the opaque
allowance ID, its consuming request UUID, and any durable reason reference.
An arbitrary reason requires an existing, retrievable reference bound to the
approval. A host without suitable existing storage must leave execution unavailable.

The supported lanes are original outgoing transport or callback delivery and
eligible incoming handler recovery on the owning destination with its existing
reliable runtime. Controlled execution uses a native synchronous connection,
which can be named with `talkto.recovery.queue_connection`. Ordinary queue
routing stays in place. A DLQ row is optional. Legacy incoming execution,
asynchronous recovery, and recovery with missing or uncertain evidence are
unsupported. The eligibility evaluator, dispatch claiming service, pipelines,
and underlying `TalktoMessageRecoveryService` remain internal.

Use `TalktoRecoveryResultData::toArray()` for the structured result.
`operation` is `inspect` or `recover`. `status` is `eligible`, `denied`,
`completed`, `failed`, `dispatch_failed`, or `investigation_required`.
`reason`, `category`, and `action` are machine-readable codes when available.
`eligible` describes an inspection or definite denial. `allowance_consumed`
reports known consumption. `snapshot` contains pre-execution direction and
message statuses. It does not reflect later execution.
`transport_outcome`, `destination_outcome`, `destination_status`, `http_status`,
and `transport_response_received` describe available execution evidence.
A null value means evidence is unavailable or does not apply.
`isEligible()` identifies an eligible inspection, `isDenied()` a
denial, `isCompleted()` a completed controlled action, and
`requiresInvestigation()` an outcome requiring review. A completed transport
does not establish destination business success. Handler completion does not
establish delivery of its result to the source, and a skipped handler is a
separate outcome.

```bash
php artisan talkto:recover-message ORIGINAL_ID --direction=incoming --operator=ops-42 --reason=handler_safety_verified --request-id=EXISTING_APPROVAL_UUID
```

The command inspects by default. `--dry-run` explicitly inspects and
`--execute` explicitly asks for execution. The two switches are mutually
exclusive. The CLI itself does not authenticate an operator from
`--operator`. The host must validate a trusted CLI principal independently.
Use `--json` for the structured recovery result. An input error has
`operation`, `status=invalid_input`, `reason`, and `message`. The command
emits one JSON document. Host code
that independently writes to the console can affect the surrounding output.
Command arguments can appear in shell history and process listings, so prefer
approved non-sensitive reason codes and keep detailed reasons in the host's
protected approval record.
The approved codes are `peer_delivery_reconciled`, `peer_idempotency_verified`,
`callback_delivery_reconciled`, and `handler_safety_verified`.

| Exit code | Meaning |
| --- | --- |
| `0` | Eligible inspection or completed controlled action. This can include transport only or a skipped handler. |
| `1` | Denied, known handler failure, or confirmed dispatch failure. |
| `2` | Invalid input or conflicting execution options. |
| `3` | Investigation required or execution outcome unknown. Investigate before considering further action. |

## Application testing facade

`Mrezdev\LaravelTalkto\Facades\Talkto` provides these additive testing methods:

```php
public static function fake(): void;
public static function assertSent(string $target, string $command, ?callable $callback = null): void;
public static function assertNotSent(string $target, string $command, ?callable $callback = null): void;
public static function assertNothingSent(): void;
public static function assertSentTimes(string $target, string $command, int $times, ?callable $callback = null): void;
```

Prepare the normal testing database and targets, then call `Talkto::fake()` before resolving send services or running the application action. Assertions count new persisted outgoing messages after the latest activation, including messages that have not been delivered; idempotent reuse counts once and retries do not add messages. Existing records are excluded. Target aliases work, and predicates receive the current `TalktoMessage` or configured subclass. Nonnegative exact counts are supported. Laravel application recreation isolates fake state automatically.

`Talkto::fake()` prevents Talkto remote delivery only. It does not globally fake Laravel queues or HTTP requests. It replaces `TalktoHttpClient` in the current application process and supplies a synthetic successful acknowledgment, preserving the existing message construction and job pipeline. Separate queue workers do not inherit the replacement. No configuration or migration is added. The `Testing\TalktoFake` implementation is internal.

See [testing examples and scope details](testing.md#testing-application-integrations) for payload, count, negative, and nothing-sent assertions.

## Advanced extension points

- Replace outgoing HTTP transport by binding `TalktoHttpClient`.
  Implement `TalktoHttpClientWithOptions` when the custom transport should
  receive package-managed HTTP options such as SSL verification and CA bundles.
- Register incoming handlers through config or `TalktoIncomingHandlerRegistryContract`.
- Register outgoing targets through config or `TalktoOutgoingTargetRegistryContract`.
- Implement `SourceActionContract` for transactional outgoing source work.
- Implement `ResultCallbackSenderContract` or `ResultCallbackReceiverContract`
  when a host needs custom callback behavior.
- Bind `Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority` for controlled
  recovery. Use `Mrezdev\LaravelTalkto\Support\TalktoIncomingRecoveryAuthority`
  for incoming handlers and
  `Mrezdev\LaravelTalkto\Support\TalktoIncomingExceptionRecoveryAuthority`
  for historical handler exceptions.
- Configure custom model classes through `talkto.models.*`; custom classes should
  extend the package base models:
  - `Mrezdev\LaravelTalkto\Models\TalktoMessage`
  - `Mrezdev\LaravelTalkto\Models\TalktoAttempt`
  - `Mrezdev\LaravelTalkto\Models\TalktoEvent`
  - `Mrezdev\LaravelTalkto\Models\TalktoDeadLetter`
  - `Mrezdev\LaravelTalkto\Models\TalktoNonce`

## Events and exceptions

Laravel Talkto stores message timeline rows in `TalktoEvent` records. No Laravel
event class is currently documented as public API.

Public exceptions that host apps may catch are:

- `Mrezdev\LaravelTalkto\Exceptions\TalktoException`
- `Mrezdev\LaravelTalkto\Exceptions\InvalidTalktoSignatureException`
- `Mrezdev\LaravelTalkto\Exceptions\TalktoJsonEncodingException`
- `Mrezdev\LaravelTalkto\Exceptions\TalktoCommandNotAllowedException`
- `Mrezdev\LaravelTalkto\Exceptions\TalktoIdempotencyException`
- `Mrezdev\LaravelTalkto\Exceptions\TalktoPayloadHashMismatchException`
- `Mrezdev\LaravelTalkto\Exceptions\UnknownTalktoIncomingCommand`
- `Mrezdev\LaravelTalkto\Exceptions\UnknownTalktoOutgoingTarget`
- `Mrezdev\LaravelTalkto\Exceptions\InvalidTalktoIncomingHandler`
- `Mrezdev\LaravelTalkto\Exceptions\InvalidTalktoOutgoingTarget`

## What is internal

The following categories are internal unless a specific class is documented
above:

- HTTP and panel controllers.
- Queue jobs.
- Pipeline classes.
- Default implementations behind callback and HTTP contracts.
- Envelope builders, signature verifiers, nonce ledger internals, current-service
  guards, pruning/recovery internals, and command resolution internals.
- Panel query/action/presenter support classes.
- Scaffolding resolver/writer/renderer internals and scaffold result objects.
- Migration class internals and Blade view implementation details.
- Tests, test fixtures, and private helper methods.

Classes marked with `@internal` are not intended for host application extension
or direct use.

## Safe usage examples

Implement an incoming handler:

```php
use Mrezdev\LaravelTalkto\Contracts\TalktoIncomingCommandHandler;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Services\TalktoIncomingCommandResult;

final class CreateOrderHandler implements TalktoIncomingCommandHandler
{
    public function handle(TalktoMessage $message): TalktoIncomingCommandResult
    {
        return TalktoIncomingCommandResult::succeeded([
            'accepted' => true,
        ]);
    }
}
```

Create an outgoing message:

```php
use Mrezdev\LaravelTalkto\Services\TalktoOutgoingMessageFactory;

$message = app(TalktoOutgoingMessageFactory::class)->create(
    target: 'billing',
    command: 'invoice.create',
    payload: ['invoice_id' => 123],
    options: ['idempotency_key' => 'invoice-123']
);
```

Override HTTP transport:

```php
use Mrezdev\LaravelTalkto\Contracts\TalktoHttpClient;
use App\Services\Talkto\AppTalktoHttpClient;

$this->app->bind(TalktoHttpClient::class, AppTalktoHttpClient::class);
```

## What not to depend on

Do not depend on:

- Controller, job, or pipeline class names.
- Private, protected, or undocumented methods.
- Internal envelope array construction details beyond documented data objects.
- Signature canonicalization internals.
- Nonce storage internals.
- Default callback sender/receiver implementation details.
- Panel support classes, query builders, and view internals.
- Scaffolding helper internals.
- Database implementation details beyond documented config, base models, and
  migrations.

## How to request a public API addition

Open an issue or pull request with:

- The host-app use case.
- The current workaround.
- The proposed contract, method, command option, or config key.
- Compatibility, migration, and security considerations.

Small, contract-based additions are preferred over exposing internal runtime
classes.
