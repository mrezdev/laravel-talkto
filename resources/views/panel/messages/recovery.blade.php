@extends(config('talkto.panel.views.layout', 'talkto::panel.layout'))

@section('title', __('talkto::panel.recovery.title'))

@section('content')
@php
    $routePrefix = config('talkto.panel.route.name', 'talkto.panel.');
    $routeParameters = ['message' => $messageId];
    $inspectionParameters = $routeParameters + ['direction' => $direction];
    // The existing message detail route gives numeric database keys precedence.
    $canLinkToMessage = $result?->snapshot !== null && ! ctype_digit($messageId)
        && preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._:-]*$/D', $messageId) === 1;
    $showInspectionForm = $result === null
        ? $error === null || in_array($error, ['invalid_request', 'invalid_confirmation', 'inspection_unavailable'], true)
        : $result->operation === 'inspect' && ! $result->isEligible();
@endphp

<div class="mx-auto max-w-3xl space-y-5">
    <header class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0">
            <h2 class="text-2xl font-semibold text-slate-950">{{ __('talkto::panel.recovery.title') }}</h2>
            <dl class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-sm text-slate-700">
                <div class="min-w-0">
                    <dt class="inline font-medium">{{ __('talkto::panel.messages.table.message_id') }}</dt>
                    <dd class="inline break-all font-mono">{{ $messageId }}</dd>
                </div>
                <div>
                    <dt class="inline font-medium">{{ __('talkto::panel.messages.table.direction') }}</dt>
                    <dd class="inline">{{ in_array($direction, ['incoming', 'outgoing'], true) ? __('talkto::panel.messages.directions.'.$direction) : __('talkto::panel.recovery.not_established') }}</dd>
                </div>
            </dl>
        </div>
        <a href="{{ $canLinkToMessage ? route($routePrefix.'messages.show', $routeParameters) : route($routePrefix.'messages.index') }}" class="inline-flex w-fit shrink-0 items-center rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 shadow-sm hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-700">
            {{ __($canLinkToMessage ? 'talkto::panel.common.back_to_message' : 'talkto::panel.common.back_to_messages') }}
        </a>
    </header>

    @if ($error !== null)
        <div role="alert" class="rounded-md border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
            {{ __(\Illuminate\Support\Facades\Lang::has('talkto::panel.recovery.errors.'.$error) ? 'talkto::panel.recovery.errors.'.$error : 'talkto::panel.recovery.errors.unavailable') }}
        </div>
    @endif

    @if ($result !== null)
        @include('talkto::panel.messages.recovery-result', ['result' => $result])
    @endif

    @if ($showInspectionForm)
        <section class="rounded-lg border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="recovery-inspect-heading">
            <h3 id="recovery-inspect-heading" class="text-base font-semibold text-slate-950">{{ __('talkto::panel.recovery.inspect_title') }}</h3>
            <p class="mt-1 text-sm text-slate-700">{{ __('talkto::panel.recovery.inspect_help') }}</p>
            <form method="POST" action="{{ route($routePrefix.'messages.recovery.inspect', $routeParameters) }}" class="mt-5 space-y-4" autocomplete="off">
                @csrf
                <input type="hidden" name="direction" value="{{ $direction }}">
                <div>
                    <label for="recovery-request-id" class="block text-sm font-medium text-slate-950">{{ __('talkto::panel.recovery.request_id') }}</label>
                    <input id="recovery-request-id" name="request_id" type="text" required spellcheck="false" aria-describedby="recovery-request-id-help" class="mt-1 block w-full rounded-md border border-slate-400 px-3 py-2 text-sm text-slate-950 focus:border-slate-700 focus:outline focus:outline-2 focus:outline-offset-1 focus:outline-slate-700">
                    <p id="recovery-request-id-help" class="mt-1 text-sm text-slate-600">{{ __('talkto::panel.recovery.request_id_help') }}</p>
                </div>
                <div>
                    <label for="recovery-reason" class="block text-sm font-medium text-slate-950">{{ __('talkto::panel.recovery.reason') }}</label>
                    <input id="recovery-reason" name="reason" type="text" list="recovery-reasons" required maxlength="200" aria-describedby="recovery-reason-help" class="mt-1 block w-full rounded-md border border-slate-400 px-3 py-2 text-sm text-slate-950 focus:border-slate-700 focus:outline focus:outline-2 focus:outline-offset-1 focus:outline-slate-700">
                    <datalist id="recovery-reasons">
                        @foreach (['peer_delivery_reconciled', 'peer_idempotency_verified', 'callback_delivery_reconciled', 'handler_safety_verified'] as $code)
                            <option value="{{ $code }}">{{ __('talkto::panel.recovery.reason_codes.'.$code) }}</option>
                        @endforeach
                    </datalist>
                    <p id="recovery-reason-help" class="mt-1 text-sm text-slate-600">{{ __('talkto::panel.recovery.reason_help') }}</p>
                </div>
                <button type="submit" class="rounded-md bg-slate-950 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-700">{{ __('talkto::panel.recovery.inspect') }}</button>
            </form>
        </section>
    @endif

    @if ($result?->isEligible() && $confirmation !== null)
        @php
            $approvedReasonCode = $approvedReasonCode ?? null;
            $approvedReasonLabel = $approvedReasonCode !== null
                ? 'talkto::panel.recovery.reason_codes.'.$approvedReasonCode
                : 'talkto::panel.recovery.approved_custom_reason';
        @endphp
        <section class="rounded-lg border border-amber-300 bg-white p-5 shadow-sm" aria-labelledby="recovery-confirm-heading">
            <h3 id="recovery-confirm-heading" class="text-base font-semibold text-slate-950">{{ __('talkto::panel.recovery.confirm_title') }}</h3>
            <p id="recovery-confirm-help" class="mt-1 text-sm text-slate-700">{{ __('talkto::panel.recovery.confirm_help') }}</p>
            <dl class="mt-4 text-sm">
                <dt class="font-medium text-slate-700">{{ __('talkto::panel.recovery.approved_reason') }}</dt>
                <dd class="mt-0.5 text-slate-950">{{ __($approvedReasonLabel) }}</dd>
            </dl>
            <form method="POST" action="{{ route($routePrefix.'messages.recovery.execute', $routeParameters) }}" class="mt-4 flex flex-wrap items-center gap-3" aria-describedby="recovery-confirm-help">
                @csrf
                <input type="hidden" name="direction" value="{{ $direction }}">
                <input type="hidden" name="confirmation" value="{{ $confirmation }}">
                <button type="submit" class="rounded-md border border-amber-400 bg-amber-50 px-4 py-2 text-sm font-semibold text-amber-950 hover:bg-amber-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-700">{{ __('talkto::panel.recovery.confirm') }}</button>
                <a href="{{ route($routePrefix.'messages.recovery.show', $inspectionParameters) }}" class="rounded-md px-2 py-2 text-sm font-medium text-slate-700 underline underline-offset-2 hover:text-slate-950 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-700">{{ __('talkto::panel.recovery.new_inspection') }}</a>
            </form>
        </section>
    @endif

    @if ($result !== null)
        @include('talkto::panel.messages.recovery-history', ['history' => $history])
    @endif
</div>
@endsection
