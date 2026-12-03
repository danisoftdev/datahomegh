@extends('layouts.admin')

@section('title', __('MoMo payment') . ' #' . $submission->id . ' — ' . config('app.name'))
@section('heading', __('MoMo payment') . ' #' . $submission->id)

@section('content')
    <div class="grid gap-6 lg:grid-cols-2">
        <div class="space-y-4 rounded-xl border border-white/10 bg-[#16213E]/80 p-6">
            <dl class="space-y-3 text-sm">
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">{{ __('Customer') }}</dt>
                    <dd class="text-white">{{ $submission->user?->username }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">{{ __('Type') }}</dt>
                    <dd class="text-white">
                        {{ $submission->purpose === \App\Models\MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION ? __('Agent registration fee') : __('Agent shop order') }}
                    </dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">{{ __('Amount') }}</dt>
                    <dd class="font-bold text-[#FFD700]">{{ number_format((float) $submission->amount, 2) }} GHS</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">{{ __('Status') }}</dt>
                    <dd class="capitalize text-white">{{ $submission->status }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">{{ __('Submitted') }}</dt>
                    <dd class="text-white">{{ $submission->created_at?->format('Y-m-d H:i') }}</dd>
                </div>
                @if ($submission->reviewed_at)
                    <div class="flex justify-between gap-4">
                        <dt class="text-slate-500">{{ __('Reviewed') }}</dt>
                        <dd class="text-white">{{ $submission->reviewed_at->format('Y-m-d H:i') }} · {{ $submission->reviewer?->username }}</dd>
                    </div>
                @endif
                @if ($submission->rejection_reason)
                    <div>
                        <dt class="text-slate-500">{{ __('Rejection note') }}</dt>
                        <dd class="mt-1 text-red-200">{{ $submission->rejection_reason }}</dd>
                    </div>
                @endif
            </dl>

            @if ($submission->purpose === \App\Models\MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION)
                <p class="pt-2 text-sm text-slate-300">
                    <a href="{{ route('admin.users.show', $submission->user_id) }}" class="text-[#FFD700] hover:underline">{{ __('View agent profile') }}</a>
                    {{ __('— approving here moves the agent to pending approval (same as Paystack registration).') }}
                </p>
            @else
                <h2 class="pt-2 text-sm font-semibold text-[#FFD700]">{{ __('Linked orders') }}</h2>
                <ul class="space-y-2 text-sm text-slate-300">
                    @foreach ($submission->orders as $order)
                        <li>
                            <a href="{{ route('admin.orders.show', $order) }}" class="text-[#FFD700] hover:underline">#{{ $order->id }}</a>
                            · {{ $order->network }} · {{ $order->phone_number }}
                            · {{ number_format((float) $order->amount, 2) }} GHS
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div class="space-y-4 rounded-xl border border-white/10 bg-[#16213E]/80 p-6">
            <h2 class="text-sm font-semibold text-[#FFD700]">{{ __('Payment screenshot') }}</h2>
            <a href="{{ asset('storage/'.$submission->receipt_path) }}" target="_blank" rel="noopener" class="block">
                <img src="{{ asset('storage/'.$submission->receipt_path) }}" alt="{{ __('MoMo receipt') }}" class="max-h-[480px] w-full rounded-lg border border-white/10 object-contain bg-black/40" />
            </a>
            <p class="text-xs text-slate-500">{{ __('Open image in a new tab for a closer look.') }}</p>

            @if ($submission->isPending())
                <div class="flex flex-wrap gap-3 pt-2">
                    <form method="post" action="{{ route('admin.momo-payments.approve', $submission) }}">
                        @csrf
                        <button type="submit" class="rounded-lg bg-emerald-600 px-5 py-2 text-sm font-semibold text-white hover:bg-emerald-500">{{ __('Verify payment') }}</button>
                    </form>
                    <form method="post" action="{{ route('admin.momo-payments.reject', $submission) }}" class="flex flex-1 flex-wrap items-end gap-2">
                        @csrf
                        <input type="text" name="rejection_reason" placeholder="{{ __('Optional reason for customer') }}" class="min-w-48 flex-1 rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 text-sm text-white" />
                        <button type="submit" class="rounded-lg border border-red-500/50 px-5 py-2 text-sm font-semibold text-red-300 hover:bg-red-500/10">{{ __('Reject') }}</button>
                    </form>
                </div>
            @endif
        </div>
    </div>
@endsection