<?php

namespace Mrezdev\LaravelTalkto\Http\Controllers\Panel;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Enums\TalktoMessageDirection;
use Mrezdev\LaravelTalkto\Services\Panel\TalktoPanelRecoveryHistory;
use Mrezdev\LaravelTalkto\Support\Panel\TalktoPanelAuthorizer;
use Mrezdev\LaravelTalkto\Support\Panel\TalktoPanelRecoveryAccess;
use Mrezdev\LaravelTalkto\Support\Panel\TalktoPanelRecoveryConfirmation;
use Mrezdev\LaravelTalkto\Support\Panel\TalktoPanelRecoveryHeaders;
use Mrezdev\LaravelTalkto\Support\Panel\TalktoPanelRecoverySession;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** @internal Single-message recovery inside the optional administration panel. */
final class TalktoPanelMessageRecoveryController
{
    public function __construct(
        private readonly TalktoPanelAuthorizer $panel,
        private readonly TalktoPanelRecoveryAccess $access,
        private readonly TalktoPanelRecoveryConfirmation $confirmation,
        private readonly TalktoPanelRecoveryHistory $history,
    ) {}

    public function show(Request $http, string $message): Response
    {
        $direction = $this->direction($http->query('direction'));
        $operator = $this->check($http, $message, $direction);
        if ($operator instanceof Response) {
            return $operator;
        }

        return $this->page($http, $message, (string) $direction);
    }

    public function inspect(Request $http, string $message): Response
    {
        $body = $this->submitted($http);
        $direction = $this->direction($body['direction'] ?? null);
        $operator = $this->check($http, $message, $direction);
        if ($operator instanceof Response) {
            return $operator;
        }

        $direction = (string) $direction;

        try {
            if (! is_string($body['reason'] ?? null)
                || ! is_string($body['request_id'] ?? null)) {
                throw new InvalidArgumentException;
            }

            $request = new TalktoRecoveryRequest($message, $direction, $operator['id'], 'user', $body['reason'], $body['request_id']);
        } catch (InvalidArgumentException) {
            return $this->page($http, $message, $direction, status: 422, error: 'invalid_request');
        }

        try {
            $result = app(TalktoRecoveryContract::class)->inspect($request);
            $eligible = $result->isEligible();

            if ($result->operation !== 'inspect' || (($eligible || $result->snapshot !== null) && ($result->snapshot['direction'] ?? null) !== $direction)) {
                return $this->page($http, $message, $direction, status: 422, error: 'inspection_unavailable');
            }

            $confirmation = $eligible ? $this->confirmation->issue($http, $request, $operator) : null;

            return $this->page(
                $http,
                $message,
                $direction,
                $result,
                $confirmation,
                $this->history->forResult($request, $result),
                $eligible ? 200 : $this->resultStatus($result),
                approvedReasonCode: $eligible ? $request->auditReasonCode() : null,
            );
        } catch (Throwable) {
            return $this->error($http, 'inspection_unavailable', 422);
        }
    }

    public function execute(Request $http, string $message): Response
    {
        $body = $this->submitted($http);
        $direction = $this->direction($body['direction'] ?? null);
        $operator = $this->check($http, $message, $direction);
        if ($operator instanceof Response) {
            return $operator;
        }

        $direction = (string) $direction;

        if (array_key_exists('reason', $body) || array_key_exists('request_id', $body)) {
            return $this->page($http, $message, $direction, status: 422, error: 'invalid_confirmation');
        }

        $request = $this->confirmation->request($http, $message, $direction, $operator, $body['confirmation'] ?? null);
        if ($request === null) {
            return $this->page($http, $message, $direction, status: 422, error: 'invalid_confirmation');
        }

        try {
            $http->attributes->set(TalktoPanelRecoveryHeaders::EXECUTING, true);
            $result = app(TalktoRecoveryContract::class)->recover($request);
            if ($result->operation !== 'recover' || ($result->snapshot !== null && ($result->snapshot['direction'] ?? null) !== $direction)) {
                return $this->error($http, 'execution_unavailable', 409);
            }

            return $this->page($http, $message, $direction, $result,
                history: $this->history->forResult($request, $result), status: $this->resultStatus($result));
        } catch (Throwable) {
            return $this->error($http, 'execution_unavailable', 409);
        }
    }

    /** @return array{id: string, principal: class-string}|Response */
    private function check(Request $http, string $message, ?string $direction): array|Response
    {
        if (! TalktoPanelRecoveryAccess::enabled()) {
            return $this->error($http, 'recovery_disabled', 404);
        }

        if ($http->attributes->get(TalktoPanelRecoverySession::CHECKED) !== true) {
            return $this->error($http, 'runtime_unavailable', 403);
        }

        try {
            $this->panel->authorize();
        } catch (Throwable) {
            return $this->error($http, 'forbidden', 403);
        }

        if ($direction === null || ! TalktoPanelRecoveryAccess::supportsMessageId($message)) {
            return $this->error($http, 'invalid_request', 422);
        }

        return $this->access->operator($http, $message, $direction) ?? $this->error($http, 'forbidden', 403);
    }

    private function direction(mixed $direction): ?string
    {
        return is_string($direction) ? TalktoMessageDirection::tryFrom($direction)?->value : null;
    }

    /** @return array<array-key, mixed> */
    private function submitted(Request $http): array
    {
        // TrimStrings has already run. Keep the reason exactly as submitted in the supported body formats.
        $content = $http->getContent();
        if (strlen($content) > 8192) {
            return [];
        }

        $type = strtolower(trim(explode(';', $http->headers->get('Content-Type') ?? '')[0]));
        try {
            if ($http->isJson()) {
                $values = json_decode($content, true, flags: JSON_THROW_ON_ERROR);

                return is_array($values) ? $values : [];
            }

            if ($type !== 'application/x-www-form-urlencoded') {
                return [];
            }

            if ($content === '') {
                return (int) $http->headers->get('Content-Length') === 0 ? $http->request->all() : [];
            }

            parse_str($content, $values);

            return $values;
        } catch (Throwable) {
            return [];
        }
    }

    private function resultStatus(TalktoRecoveryResultData $result): int
    {
        return match (true) {
            $result->isCompleted() => 200,
            $result->requiresInvestigation() => 409,
            in_array($result->reason, ['authorization_required', 'authorization_denied'], true) => 403,
            in_array($result->reason, ['message_not_found', 'wrong_service'], true) => 404,
            default => 422,
        };
    }

    private function page(
        Request $http,
        string $message,
        string $direction,
        ?TalktoRecoveryResultData $result = null,
        ?string $confirmation = null,
        ?array $history = null,
        int $status = 200,
        ?string $error = null,
        ?string $approvedReasonCode = null,
    ): Response {
        if ($http->expectsJson()) {
            return $error === null
                ? response()->json(['result' => $result?->toArray(), 'confirmation' => $confirmation, 'history' => $history], $status)
                : response()->json(['error' => $error], $status);
        }

        return response()->view('talkto::panel.messages.recovery', [
            'messageId' => $message,
            'direction' => $direction,
            'result' => $result,
            'confirmation' => $confirmation,
            'history' => $history,
            'error' => $error,
            'approvedReasonCode' => $approvedReasonCode,
        ], $status);
    }

    private function error(Request $http, string $error, int $status): Response
    {
        return $http->expectsJson()
            ? response()->json(['error' => $error], $status)
            : response(__('talkto::panel.recovery.errors.'.$error), $status);
    }
}
