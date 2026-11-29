<?php

namespace Mrezdev\LaravelTalkto\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** @internal Evidence of a positively enrolled allowance, including its consumed state. */
final readonly class TalktoRecoveryAllowance
{
    public function __construct(
        public string $id,
        public ?string $consumedBy = null,
        public ?string $reasonReference = null,
    ) {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,99}$/D', $id) !== 1
            || ($consumedBy !== null && ! Str::isUuid($consumedBy))
            || ($reasonReference !== null && ! Str::isUuid($reasonReference))) {
            throw new InvalidArgumentException('Invalid durable recovery allowance evidence.');
        }
    }
}
