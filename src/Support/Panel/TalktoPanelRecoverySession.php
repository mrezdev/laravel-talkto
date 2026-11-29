<?php

namespace Mrezdev\LaravelTalkto\Support\Panel;

use Closure;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;

/** @internal Requires a live browser session and its CSRF token for recovery. */
final class TalktoPanelRecoverySession extends VerifyCsrfToken
{
    public const CHECKED = 'talkto.panel.recovery.session_checked';

    /** @param Request $request */
    public function handle($request, Closure $next)
    {
        if (! $request->hasSession() || ! $request->session()->isStarted()) {
            return $request->expectsJson()
                ? response()->json(['error' => 'runtime_unavailable'], 403)
                : response(__('talkto::panel.recovery.errors.runtime_unavailable'), 403);
        }

        // Keep requiring the session token even when the host skips ordinary web checks.
        if (! $this->isReading($request) && ($request->query->has('_token') || ! $this->tokensMatch($request))) {
            throw new TokenMismatchException;
        }

        $request->attributes->set(self::CHECKED, true);

        try {
            return $next($request);
        } finally {
            $request->attributes->remove(self::CHECKED);
        }
    }
}
