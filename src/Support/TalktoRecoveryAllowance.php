<?php

namespace Mrezdev\LaravelTalkto\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Evidence of a positively enrolled, durable allowance returned by the host authority. */
final readonly class TalktoRecoveryAllowance
{
    /**
     * A consumed allowance retains the request UUID in consumedBy. A reason
     * reference identifies the host's durable, request-bound approval record.
     */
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
