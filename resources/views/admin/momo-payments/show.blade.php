@extends('layouts.admin')

@section('title', __('MoMo payment') . ' #' . $submission->id . ' — ' . config('app.name'))
@section('heading', __('MoMo payment') . ' #' . $submission->id)

@section('content')
    <p class="mb-4">
        <a href="{{ route('admin.momo-payments.index', ['status' => $submission->status]) }}" class="text-sm text-[#FFD700] hover:underline">← {{ __('Back to MoMo payments') }}</a>
    </p>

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
                        @if ($submission->purpose === \App\Models\MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION)
                            {{ __('Agent registration fee') }}
                        @elseif ($submission->purpose === \App\Models\MomoPaymentSubmission::PURPOSE_WALLET_TOPUP)
                            {{ __('Wallet top-up') }}
                        @else
                            {{ __('Agent shop order') }}
                        @endif
                    </dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">{{ __('Amount') }}</dt>
                    <dd class="font-bold text-[#FFD700]">{{ number_format((float) $submission->amount, 2) }} GHS</dd>
                </div>
                @if ($submission->momo_transaction_id)
                    <div class="flex justify-between gap-4">
                        <dt class="text-slate-500">{{ __('Transaction ID') }}</dt>
                        <dd class="font-mono text-white">{{ $submission->momo_transaction_id }}</dd>
                    </div>
                @endif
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

            @if ($submission->purpose === \App\Models\MomoPaymentSubmission::PURPOSE_WALLET_TOPUP)
                <p class="pt-2 text-sm text-slate-300">{{ __('Approving credits this customer’s platform wallet.') }}</p>
            @elseif ($submission->purpose === \App\Models\MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION)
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
            <h2 class="text-sm font-semibold text-[#FFD700]">{{ __('Claim details') }}</h2>

            @if (filled($submission->momo_transaction_id))
                <div class="rounded-lg border border-white/10 bg-black/30 px-4 py-3">
                    <p class="text-xs uppercase tracking-wide text-slate-500">{{ __('MoMo Transaction ID') }}</p>
                    <p class="mt-1 break-all font-mono text-lg text-white">{{ $submission->momo_transaction_id }}</p>
                    <p class="mt-2 text-xs text-slate-500">{{ __('Match this ID on your MoMo statement before approving.') }}</p>
                </div>
            @else
                <p class="text-sm text-amber-200">{{ __('No Transaction ID on this submission (legacy receipt upload).') }}</p>
            @endif

            @if (filled($submission->receipt_path))
                <div>
                    <p class="mb-2 text-xs text-slate-500">{{ __('Receipt screenshot') }}</p>
                    <a href="{{ asset('storage/'.$submission->receipt_path) }}" target="_blank" rel="noopener" class="block">
                        <img src="{{ asset('storage/'.$submission->receipt_path) }}" alt="{{ __('MoMo receipt') }}" class="max-h-[480px] w-full rounded-lg border border-white/10 object-contain bg-black/40" />
                    </a>
                </div>
            @endif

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
            @elseif ($submission->status === \App\Models\MomoPaymentSubmission::STATUS_APPROVED)
                <p class="text-sm text-emerald-300">{{ __('This claim was approved. No further action needed.') }}</p>
            @elseif ($submission->status === \App\Models\MomoPaymentSubmission::STATUS_REJECTED)
                <p class="text-sm text-red-300">{{ __('This claim was rejected.') }}</p>
            @endif
        </div>
    </div>
@endsection