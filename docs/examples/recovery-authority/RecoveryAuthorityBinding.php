<?php

declare(strict_types=1);

namespace App\TalktoRecovery;

use Closure;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Mrezdev\LaravelTalkto\Models\TalktoMessage;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryAuthority;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;

final class RecoveryAuthorityBinding
{
    /**
     * Resolve CLI claims at call time using the host's existing authenticated operations runner.
     *
     * @param  Closure(Application): (?array{
     *     actor: Authenticatable,
     *     service: string,
     *     message_id: string,
     *     direction: string,
     *     request_id: string,
     *     journal_id: int,
     *     expires_at: int
     * })  $trustedCliInvocation
     */
    public static function register(Application $app, string $journalTable, Closure $trustedCliInvocation): void
    {
        $app->bind(
            TalktoRecoveryAuthority::class,
            static fn (Application $container): TalktoRecoveryAuthority => new JournalRecoveryAuthority(
                (new TalktoMessage)->getConnection(),
                $journalTable,
                static function (
                    string $ability,
                    TalktoRecoveryRequest $request,
                    string $service,
                    int $journalId,
                ) use ($container, $trustedCliInvocation): bool {
                    $principal = match ($request->operatorType) {
                        'user' => self::webPrincipal($container),
                        'cli' => self::cliPrincipal($trustedCliInvocation($container), $request, $service, $journalId),
                        default => null,
                    };
                    $identifier = $principal?->getAuthIdentifier();
                    if ((! is_string($identifier) && ! is_int($identifier)) || (string) $identifier !== $request->operatorId) {
                        return false;
                    }

                    $gate = $container->make(Gate::class);

                    return $gate->has($ability) && $gate->forUser($principal)
                        ->allows($ability, [$service, $journalId, $request->messageId, $request->direction]);
                },
            ),
        );
    }

    private static function webPrincipal(Application $app): ?Authenticatable
    {
        $http = $app->bound('request') ? $app->make('request') : null;
        $principal = $http instanceof Request ? $http->user() : null;

        return $principal instanceof Authenticatable ? $principal : null;
    }

    private static function cliPrincipal(
        ?array $claims,
        TalktoRecoveryRequest $request,
        string $service,
        int $journalId,
    ): ?Authenticatable {
        if (($claims['service'] ?? null) !== $service
            || ($claims['message_id'] ?? null) !== $request->messageId
            || ($claims['direction'] ?? null) !== $request->direction
            || ($claims['request_id'] ?? null) !== $request->requestId
            || ($claims['journal_id'] ?? null) !== $journalId
            || ! is_int($claims['expires_at'] ?? null) || $claims['expires_at'] <= time()
            || ! ($claims['actor'] ?? null) instanceof Authenticatable) {
            return null;
        }

        return $claims['actor'];
    }
}
