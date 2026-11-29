@php
    $historyLabel = static function (string $group, ?string $code): string {
        $key = 'talkto::panel.'.$group.'.'.$code;

        return $code !== null && \Illuminate\Support\Facades\Lang::has($key) ? __($key) : __('talkto::panel.recovery.not_established');
    };
@endphp

<section class="rounded-lg border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="recovery-history-heading">
    <h3 id="recovery-history-heading" class="text-base font-semibold text-slate-950">{{ __('talkto::panel.recovery.history_title') }}</h3>

    @if ($history === null)
        <p class="mt-1 text-sm text-slate-700">{{ __('talkto::panel.recovery.history_unavailable') }}</p>
    @elseif ($history === [])
        <p class="mt-1 text-sm text-slate-700">{{ __('talkto::panel.recovery.history_empty') }}</p>
    @else
        <ol class="mt-3 divide-y divide-slate-200">
            @foreach ($history as $event)
                <li class="py-3">
                    <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between">
                        <p class="text-sm font-medium text-slate-950">{{ $historyLabel('recovery.events', $event['event']) }}</p>
                        @if ($event['timestamp'] !== null)
                            <time datetime="{{ $event['timestamp'] }}" class="text-sm text-slate-600">{{ $event['timestamp'] }}</time>
                        @endif
                    </div>
                    <dl class="mt-2 grid gap-2 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="font-medium text-slate-700">{{ __('talkto::panel.messages.table.old_status') }}</dt>
                            <dd>{{ $historyLabel('messages.statuses', $event['old_status']) }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-slate-700">{{ __('talkto::panel.messages.table.new_status') }}</dt>
                            <dd>{{ $historyLabel('messages.statuses', $event['new_status']) }}</dd>
                        </div>
                        @if ($event['reason'] !== null)
                            <div>
                                <dt class="font-medium text-slate-700">{{ __('talkto::panel.recovery.reason') }}</dt>
                                <dd>{{ $historyLabel('recovery.reason_codes', $event['reason']) }}</dd>
                            </div>
                        @endif
                        @if ($event['outcome'] !== null)
                            <div>
                                <dt class="font-medium text-slate-700">{{ __('talkto::panel.recovery.fields.outcome') }}</dt>
                                <dd>{{ $historyLabel('recovery.outcomes', $event['outcome']) }}</dd>
                            </div>
                        @endif
                    </dl>
                </li>
            @endforeach
        </ol>
        <p class="mt-3 text-sm text-slate-600">{{ __('talkto::panel.recovery.history_limit') }}</p>
    @endif
</section>
