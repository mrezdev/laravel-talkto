<?php

namespace Mrezdev\LaravelTalkto\Support\Panel;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as LaravelResponse;
use Symfony\Component\HttpFoundation\Response;

/** @internal Prevents browser and intermediary caches retaining recovery responses. */
final class TalktoPanelRecoveryHeaders
{
    public const EXECUTING = 'talkto.panel.recovery.executing';

    public function handle(Request $request, Closure $next): Response
    {
        if (! TalktoPanelRecoveryAccess::enabled()) {
            $response = $this->error($request, 'recovery_disabled', 404);
        } elseif ($request->query->has('reason') || $request->query->has('request_id') || $request->query->has('confirmation')) {
            // Reject this before web middleware can retain the URL in the session.
            $response = $this->error($request, 'invalid_request', 422);
        } else {
            $response = $next($request);
        }

        $status = $response->getStatusCode();
        if ($status === 419) {
            $response = $this->error($request, 'csrf_token_mismatch', 419);
        } elseif ($status >= 500) {
            $executing = $request->attributes->get(self::EXECUTING) === true;
            $response = $this->error($request, $executing ? 'execution_unavailable' : 'runtime_unavailable', $executing ? 409 : 503);
        } elseif (in_array($status, [401, 403], true)
            && ($response instanceof JsonResponse || $response instanceof LaravelResponse)
            && $response->exception !== null) {
            // Inherited authentication middleware may render exception details in debug mode.
            $response = $this->error($request, 'forbidden', $status);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function error(Request $request, string $error, int $status): Response
    {
        return $request->expectsJson()
            ? response()->json(['error' => $error], $status)
            : response(__('talkto::panel.recovery.errors.'.$error), $status);
    }
}
