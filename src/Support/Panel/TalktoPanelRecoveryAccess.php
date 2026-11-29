<?php

namespace Mrezdev\LaravelTalkto\Support\Panel;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Mrezdev\LaravelTalkto\Enums\TalktoMessageDirection;
use Throwable;

/** @internal Panel permission for a controlled recovery request. */
final class TalktoPanelRecoveryAccess
{
    public static function enabled(): bool
    {
        return config('talkto.panel.enabled', false) === true
            && config('talkto.panel.actions.recovery_enabled', false) === true;
    }

    public function canRecover(Request $request, mixed $messageId, mixed $direction): bool
    {
        return $this->operator($request, $messageId, $direction) !== null;
    }

    public static function supportsMessageId(string $messageId): bool
    {
        // Laravel deliberately leaves several reserved characters unescaped in route URLs.
        return ! in_array($messageId, ['.', '..'], true)
            && strpbrk($messageId, '/\\?#%') === false
            && strlen($messageId) <= 100
            && preg_match('/^[^\x00-\x20\x7f]+$/uD', $messageId) === 1;
    }

    /** @return array{id: string, principal: class-string}|null */
    public function operator(Request $request, mixed $messageId, mixed $direction): ?array
    {
        if (! self::enabled() || ! is_string($messageId) || ! self::supportsMessageId($messageId) || ! is_string($direction)
            || TalktoMessageDirection::tryFrom($direction) === null) {
            return null;
        }

        try {
            $user = $request->user();
            if (! $user instanceof Authenticatable) {
                return null;
            }

            $identifier = $user->getAuthIdentifier();
            if (! is_string($identifier) && ! is_int($identifier)) {
                return null;
            }

            $identifier = (string) $identifier;
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,79}$/D', $identifier) !== 1) {
                return null;
            }

            $gate = config('talkto.panel.actions.recovery_gate', 'recoverTalktoMessage');
            if (! is_string($gate) || $gate === '' || ! Gate::has($gate)
                || ! Gate::forUser($user)->allows($gate, [$messageId, $direction])) {
                return null;
            }

            return ['id' => $identifier, 'principal' => $user::class];
        } catch (Throwable) {
            return null;
        }
    }
}
