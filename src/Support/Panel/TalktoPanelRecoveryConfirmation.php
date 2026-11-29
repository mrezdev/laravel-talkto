<?php

namespace Mrezdev\LaravelTalkto\Support\Panel;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\Request;
use Mrezdev\LaravelTalkto\Services\TalktoCurrentServiceGuard;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Throwable;

/** @internal Protects the transition from eligible inspection to browser execution. */
final class TalktoPanelRecoveryConfirmation
{
    private const PURPOSE = 'talkto-panel-recovery';

    private const LIFETIME_SECONDS = 300;

    public function __construct(
        private readonly Encrypter $encrypter,
        private readonly TalktoCurrentServiceGuard $guard,
    ) {}

    /** @param array{id: string, principal: class-string} $operator */
    public function issue(Request $http, TalktoRecoveryRequest $request, array $operator): string
    {
        return $this->encrypter->encrypt(json_encode([
            ...$this->context($http, $request->messageId, $request->direction, $operator),
            'request_id' => $request->requestId,
            'reason' => $request->reason,
            'expires_at' => now()->getTimestamp() + self::LIFETIME_SECONDS,
        ], JSON_THROW_ON_ERROR), false);
    }

    /** @param array{id: string, principal: class-string} $operator */
    public function request(Request $http, string $message, string $direction, array $operator, mixed $token): ?TalktoRecoveryRequest
    {
        if (! is_string($token) || $token === '' || strlen($token) > 4096) {
            return null;
        }

        try {
            $plaintext = $this->encrypter->decrypt($token, false);
            if (! is_string($plaintext)) {
                return null;
            }

            $data = json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! is_int($data['expires_at'] ?? null)
                || $data['expires_at'] <= now()->getTimestamp()
                || ! is_string($data['request_id'] ?? null) || ! is_string($data['reason'] ?? null)) {
                return null;
            }

            foreach ($this->context($http, $message, $direction, $operator) as $key => $value) {
                if (($data[$key] ?? null) !== $value) {
                    return null;
                }
            }

            return new TalktoRecoveryRequest($message, $direction, $operator['id'], 'user', $data['reason'], $data['request_id']);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array{id: string, principal: class-string}  $operator
     * @return array<string, string>
     */
    private function context(Request $http, string $message, string $direction, array $operator): array
    {
        return [
            'purpose' => self::PURPOSE,
            'session' => $http->session()->getId(),
            'operator_id' => $operator['id'],
            'operator_type' => 'user',
            'principal' => $operator['principal'],
            'service' => $this->guard->currentService(),
            'message_id' => $message,
            'direction' => $direction,
        ];
    }
}
