# Production Hardening

Use this checklist before a Laravel host app sends or receives Talkto traffic in production.

## Secret Management

- Store peer secrets in environment variables or a secret manager.
- Use a different shared secret for each service pair and direction when possible.
- Never commit secrets, raw signatures, raw nonce values, private URLs, or production payloads.
- Rotate secrets carefully across both services so senders and receivers stay in sync.

## V2 Signatures

Use v2-only signatures for normal production deployments:

```dotenv
TALKTO_REQUIRE_SIGNATURE=true
TALKTO_SIGNATURE_VERSION=v2
TALKTO_ACCEPT_SIGNATURE_VERSIONS=v2
```

Never use `TALKTO_REQUIRE_SIGNATURE=false` in production.

## Nonce Replay Protection

Keep v2 nonce protection enabled:

```dotenv
TALKTO_REPLAY_PROTECTION_ENABLED=true
TALKTO_REQUIRE_V2_NONCE=true
```

Publish and run the nonce migration before receiving v2 traffic. The ledger stores nonce hashes, not raw nonces.

## Timestamp Window

Keep `TALKTO_TIMESTAMP_TOLERANCE_SECONDS` narrow enough for replay resistance and wide enough for normal clock skew. The default is 300 seconds. Monitor clocks on all participating hosts.

## Source And Target Service Names

Set a stable service name in every app:

```dotenv
TALKTO_SERVICE=website-service
```

Make sure outgoing target names and incoming source names match the values signed into envelopes. A mismatch should fail verification.

Outgoing target diagnostics use the same normalized URL config as runtime. Prefer `base_url` with `receive_endpoint` and `callback_endpoint`, or explicit `receive_url` and `callback_url`.

Keep protocol identifiers free of control characters and invalid UTF-8. Talkto accepts ordinary service names and commands, including Unicode text, spaces, slashes, dots, colons, hyphens, and underscores, but rejects ASCII controls, `DEL`, `U+2028`, and `U+2029` in envelope metadata and Talkto header values before signing, routing, nonce storage, persistence, or HTTP transport.

Keep HTTP header names boring and standards-compatible. Configured Talkto header names and custom target headers must match ``^[!#$%&'*+\-.^_`|~0-9A-Za-z]+$``; spaces, tabs, CR/LF, NUL, colon, slash, `DEL`, and Unicode are rejected. All values in multi-value headers are inspected, and protocol headers such as timestamp, signature, signature version, nonce, payload hash, and message id must have exactly one logical value.

Do not repair historical unsafe identifiers by mutating signed identity fields in place. If an old outgoing row fails as `invalid_envelope_field` or `invalid_header_value_count`, inspect it safely, record an operator decision, and create a new valid replacement message through normal host code or correct the target header configuration.

## Outgoing TLS Verification

Keep outgoing HTTP TLS verification enabled in production:

```dotenv
TALKTO_HTTP_VERIFY_SSL=true
```

If a peer uses an internal certificate authority, prefer a readable CA bundle instead of disabling verification:

```dotenv
TALKTO_HTTP_CA_BUNDLE=/path/to/internal-ca.pem
```

Per-target `verify_ssl` and `ca_bundle` settings override the global HTTP settings. `talkto:security-audit` warns when effective verification is disabled, when a configured CA bundle is missing or unreadable, and when a CA bundle is ignored because verification is disabled. The panel connection registry shows the effective mode and a safe CA bundle filename label.

## Command Allowlist

Every incoming source should explicitly allow only the commands it accepts:

```php
'incoming' => [
    'website-service' => [
        'secret' => env('TALKTO_FROM_WEBSITE_SECRET'),
        'allowed_commands' => [
            'catalog.reserve-stock' => [
                'driver' => 'handler',
                'handler' => App\Talkto\Handlers\ReserveStockHandler::class,
                'idempotency' => 'required',
            ],
        ],
        'allow_all_commands' => false,
    ],
],
```

Never use `allow_all_commands=true` in production.

## Payload Contracts

Keep outgoing payload builders deterministic. Build payloads from arrays and JSON-safe primitive values, or from objects that intentionally expose JSON-safe data through collections, `Arrayable`, `JsonSerializable`, backed enums, Carbon/JSON-serializable date objects, or public properties. Format native `DateTime` values as strings explicitly before passing them to Talkto.

Talkto freezes each outgoing payload before hashing and persistence. During one freeze operation, a repeated supported object instance is converted once and memoized as a final primitive result. The frozen tree is what workers, retries, DLQ rows, callbacks, and repair commands use later. Direct callback snapshots passed into `TalktoResultCallbackData` are validated and frozen the same way before they are stored. Unsupported runtime values fail before persistence, so host tests should cover representative payloads before rollout.

Do not apply envelope identifier restrictions to business payload strings. User-facing payload values may contain multiline text, tabs, empty strings, leading/trailing spaces, Persian, Arabic, accented, CJK, emoji, and other normal content as long as the payload can be frozen into JSON-safe primitives.

## Routes

Package routes are disabled by default:

```dotenv
TALKTO_ROUTES_ENABLED=false
```

Enable them only when the host is ready to expose the package receive and callback endpoints:

```dotenv
TALKTO_ROUTES_ENABLED=true
TALKTO_ROUTES_PREFIX=api
TALKTO_ROUTE_MIDDLEWARE=api,throttle:talkto
TALKTO_RATE_LIMIT_ENABLED=true
```

Rate limiting reduces request volume. It does not replace signatures, timestamp checks, nonce protection, peer secrets, or command allowlists.

## Queue Workers And Retry Behavior

Run queue workers with your normal process manager:

```bash
php artisan queue:work
```

Review retry settings before production:

- `talkto.retry.enabled`
- `talkto.retry.outgoing_enabled`
- `talkto.retry.incoming_enabled`
- `talkto.retry.max_attempts`
- `talkto.retry.backoff_seconds`
- direction, peer, and command overrides

Incoming retries are opt-in because handlers may perform host-owned side effects.

`talkto:retry-failed` is safe to run from more than one scheduler or operator process: each selected message is locked, rechecked, moved into the dispatchable state, and tagged with a timestamped dispatch claim before the queue job is pushed. A second runner should skip the row because it is no longer in the retryable candidate pool. If a process crashes after the claim commits but before queue dispatch, `talkto:recover-stale` can recover the old `dispatch-claim:*` row after the stale threshold.

## Failed Jobs And DLQ

Keep dead-letter storage enabled unless you have a host-owned replacement:

```dotenv
TALKTO_DEAD_LETTER_ENABLED=true
TALKTO_DEAD_LETTER_AUTO_STORE=true
```

Review DLQ rows before reprocessing:

```bash
php artisan talkto:dlq-reprocess --dry-run
```

Use `--force` only for operator-approved recovery. Force can bypass safe policy limits such as max reprocess attempts, but it must not be used to steal active work: `reprocessing` dead letters, messages already carrying `dispatch-claim:*`, and messages in active sending/processing states remain blocked.

DLQ reprocess claims the original message row and the dead-letter row together when they share the configured Talkto model connection. Every package path that mutates both resources uses the same lock order: `TalktoMessage` first, then `TalktoDeadLetter`. If queue dispatch fails before a job is queued, the dead letter is marked `failed_reprocess` and the original message is restored only if it still carries the same dispatch claim and the dead letter still has the expected reprocess count.

## Controlled Message Recovery

Apply [controlled recovery](controlled-recovery.md) to one owned terminal
message with an existing host approval. Authenticate the operator through the
host, enforce a durable one-time allowance on the message connection, and
verify business or delivery safety and worker ownership independently.
Use a native synchronous recovery connection and keep ordinary queue routing.

The ordinary stale claim and DLQ procedures apply to ordinary work. A
protected controlled outcome requires authoritative reconciliation.
Preserve its evidence and ownership protections and keep older workers and
publishers away from it. Ordinary retries, stale commands, and DLQ
`--force` provide no resolution for a protected outcome.

Keep approval evidence and consumption history in the host's protected store
independently of package pruning. Use approved reason codes or approval-bound
references for audit display and keep case details out of command arguments.
Restrict optional panel recovery with the dedicated Gate, web session and
CSRF protection, and the independent host authority.

## Callback Verification

Callbacks use signed envelopes too. The source app must configure the destination as an incoming source and allow the callback command, which defaults to `talkto.result`.

Callback v2 nonces are consumed by the same nonce replay ledger. A replayed callback should be rejected with `replay_nonce_reused`.

## Durable Callback Operations

Result callbacks are queued durable outgoing messages on the destination service. A source message stuck at `destination_received` usually means callback delivery is pending or failed, not necessarily that the destination handler failed.

When a destination handler throws unexpectedly, Talkto applies the normal retry/final-failure behavior first and then queues a durable failed callback. Exception callback payloads include a safe exception class/message summary, not a stack trace. Expected business errors should still be returned explicitly with `failedRetryable()` or `failedFinal()` from the handler.

Duplicate callback queue attempts are suppressed where practical by reusing the deterministic callback message, locking that callback row during the queue decision, tagging it with a timestamped dispatch claim, and checking queued/queue-failed events for the same callback before dispatching `SendTalktoMessage`. If dispatch fails before a job is queued, Talkto reloads the callback row, verifies the exact failed claim and expected pending callback state, records `result_callback_queue_failed`, and clears that claim in one Talkto transaction. If the event write fails, the claim is left in place for stale recovery instead of being cleared without an audit event. If a process crashes after the callback claim commits but before dispatch, stale recovery can queue the existing callback message once. Failed callback delivery after a job starts remains an outgoing-message retry/DLQ/reprocess concern.

On the destination service, check:

- the original incoming message was processed
- the incoming status is `succeeded`, `skipped`, `failed_retryable`, or `failed_final`
- an outgoing callback message exists with command `talkto.result`
- the callback `parent_message_id` points to the original incoming message id
- the callback `target_service` is the original source service
- the callback status is `waiting_to_send`, `sending`, `completed`, `failed_retryable`, or `failed_final`
- callback attempts and events exist
- the DLQ does or does not contain the callback message
- queue workers are running for `SendTalktoMessage`

On the source service, check:

- callback routes or host callback route are enabled
- `TALKTO_CALLBACKS_ENABLED=true`
- incoming config allows `talkto.result` from the destination
- the callback secret matches the destination outgoing secret
- nonce, timestamp, and signature settings match
- the original outgoing message exists and matches the callback original message id

Keep `TALKTO_CALLBACKS_AUTO_DISPATCH=true` unless a host intentionally queues callbacks manually.

## Panel Access Control

The panel is disabled by default:

```dotenv
TALKTO_PANEL_ENABLED=false
```

Never enable panel routes without host-owned auth/admin middleware and the configured authorization gate. Keep POST action routes behind the same protections.

```dotenv
TALKTO_PANEL_AUTHORIZATION_ENABLED=true
TALKTO_PANEL_GATE=viewTalktoPanel
```

## Payload And Response Visibility

Keep payload and response bodies hidden in production:

```dotenv
TALKTO_PANEL_SHOW_PAYLOAD=false
TALKTO_PANEL_SHOW_RESPONSE=false
```

Redaction is a safety layer, not access control. Do not expose sensitive host data to operators who should not see it.

## Logging And Redaction

- Use `talkto.security.redacted_keys` for host-specific secret names.
- Do not log raw signatures, raw nonces, authorization headers, cookies, or full production payloads.
- Use `talkto:trace` without `--payload` by default.

## Migrations And Pruning

Publish and review migrations before running them:

```bash
php artisan vendor:publish --tag=laravel-talkto-migrations
php artisan migrate
```

Use pruning only after retention windows are approved:

```bash
php artisan talkto:prune --dry-run
php artisan talkto:prune --type=nonces --older-than=7d --dry-run
php artisan talkto:prune --type=all --limit=500
```

Message pruning is conservative and skips active/in-flight rows.

## Deployment Checklist

- `composer validate --strict` passes.
- `composer audit` passes.
- `vendor/bin/pint --test` passes.
- `vendor/bin/phpstan analyse` passes.
- `vendor/bin/pest` passes.
- Config cache is refreshed after env/config changes.
- Migrations are published, reviewed, and run in the correct order.
- Queue workers are running.
- `php artisan talkto:security-audit` has no deployment-blocking findings.
- `php artisan talkto:audit-security` has no FAIL checks.
- Package routes are intentionally enabled or intentionally disabled.
- Panel is disabled or protected by auth/admin middleware and gate.

## Post-Deploy Smoke Checks

Run these in a non-production or carefully controlled production smoke path:

```bash
php artisan talkto:report --hours=1 --direction=all --limit=20
php artisan talkto:retry-failed --dry-run
php artisan talkto:dlq-reprocess --dry-run
php artisan talkto:trace <message-id>
```

Also verify one outgoing command, one incoming command, one duplicate `message_id`, and one callback if callbacks are enabled.

## Rollback Notes

- Keep previous config values available during rollout.
- Pause or drain workers before rolling back code that changes handler behavior.
- Do not delete Talkto tables during rollback.
- If v2 rollout fails, prefer fixing secrets, timestamps, headers, or nonce migrations over disabling signatures.
- If you temporarily accept v1 during migration, document the reason and remove it after peers are upgraded.
- If controlled recovery is in use, stop new executions through the authority
  and reconcile active or uncertain work before downgrading. Follow the
  [controlled recovery rollback guidance](upgrading.md#controlled-message-recovery).
