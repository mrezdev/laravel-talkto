@php
    $presentation = match ($result->status) {
        'eligible' => 'eligible',
        'denied' => 'denied',
        'failed' => 'handler_failed',
        'dispatch_failed' => 'dispatch_failed',
        'investigation_required' => 'investigation_required',
        'completed' => match ($result->reason) {
            'transport_completed', 'handler_completed', 'handler_skipped', 'destination_result_confirmed' => $result->reason,
            default => 'unknown',
        },
        default => 'unknown',
    };
    $warning = in_array($presentation, ['investigation_required', 'unknown'], true);
    $reasonKey = $result->reason === null ? null : 'talkto::panel.recovery.reasons.'.$result->reason;
    $explainReason = $reasonKey !== null && in_array($presentation, ['denied', 'dispatch_failed', 'investigation_required'], true);
    $actionLabel = __('talkto::panel.recovery.fields.'.($result->requiresInvestigation() ? 'previously_evaluated_action' : 'action'));
    $notEstablished = __('talkto::panel.recovery.not_established');
    $displayCode = static function (string $group, ?string $code) use ($notEstablished): string {
        $key = 'talkto::panel.'.$group.'.'.$code;

        return $code !== null && \Illuminate\Support\Facades\Lang::has($key) ? __($key) : $notEstablished;
    };
    $displayBoolean = static fn (?bool $value): string => match ($value) {
        true => __('talkto::panel.recovery.yes'),
        false => __('talkto::panel.recovery.no'),
        null => $notEstablished,
    };
@endphp

<section aria-labelledby="recovery-result-heading" class="rounded-lg border p-5 shadow-sm {{ $warning ? 'border-amber-300 bg-amber-50' : 'border-slate-200 bg-white' }}">
    <div @if ($warning) role="alert" @endif>
        <h3 id="recovery-result-heading" class="text-base font-semibold {{ $warning ? 'text-amber-950' : 'text-slate-950' }}">{{ __('talkto::panel.recovery.result_titles.'.$presentation) }}</h3>
        <p class="mt-1 text-sm {{ $warning ? 'text-amber-950' : 'text-slate-700' }}">{{ __('talkto::panel.recovery.result_messages.'.$presentation) }}</p>
        @if ($explainReason && \Illuminate\Support\Facades\Lang::has($reasonKey))
            <p class="mt-2 text-sm {{ $warning ? 'text-amber-950' : 'text-slate-700' }}">{{ __($reasonKey) }}</p>
        @endif
    </div>

    @if ($result->snapshot !== null)
        <div class="mt-4 border-t border-slate-200 pt-4">
            <h4 class="text-sm font-semibold text-slate-950">{{ __('talkto::panel.recovery.snapshot_title') }}</h4>
            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                @foreach ([
                    __('talkto::panel.messages.table.direction') => $displayCode('messages.directions', $result->snapshot['direction']),
                    __('talkto::panel.recovery.fields.overall_status') => $displayCode('messages.statuses', $result->snapshot['overall_status']),
                    __('talkto::panel.recovery.fields.transport_status') => $displayCode('messages.statuses', $result->snapshot['transport_status']),
                    __('talkto::panel.recovery.fields.destination_receive_status') => $displayCode('messages.statuses', $result->snapshot['destination_receive_status']),
                    __('talkto::panel.recovery.fields.destination_action_status') => $displayCode('messages.statuses', $result->snapshot['destination_action_status']),
                    __('talkto::panel.recovery.fields.category') => $displayCode('recovery.categories', $result->category),
                    $actionLabel => $displayCode('recovery.actions', $result->action),
                ] as $label => $value)
                    <div>
                        <dt class="font-medium text-slate-700">{{ $label }}</dt>
                        <dd class="mt-0.5 text-slate-950">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    @endif

    @if ($result->operation === 'recover' && ! $result->isDenied())
        <div class="mt-4 border-t border-slate-200 pt-4">
            <h4 class="text-sm font-semibold text-slate-950">{{ __('talkto::panel.recovery.evidence_title') }}</h4>
            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                @foreach ([
                    __('talkto::panel.recovery.fields.transport_outcome') => $displayCode('recovery.outcomes', $result->transportOutcome),
                    __('talkto::panel.recovery.fields.destination_outcome') => $displayCode('recovery.outcomes', $result->destinationOutcome),
                    __('talkto::panel.recovery.fields.destination_status') => $displayCode('messages.statuses', $result->destinationStatus),
                    __('talkto::panel.recovery.fields.allowance_consumed') => $displayBoolean($result->allowanceConsumed),
                    __('talkto::panel.recovery.fields.http_status') => $result->httpStatus ?? $notEstablished,
                    __('talkto::panel.recovery.fields.transport_response_received') => $displayBoolean($result->transportResponseReceived),
                ] as $label => $value)
                    <div>
                        <dt class="font-medium text-slate-700">{{ $label }}</dt>
                        <dd class="mt-0.5 text-slate-950">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    @elseif ($result->isEligible())
        <p class="mt-4 text-sm text-slate-700">{{ __('talkto::panel.recovery.allowance_available') }}</p>
    @endif
</section>
