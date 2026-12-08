@extends('layouts.admin')

@section('title', __('MoMo payments') . ' — ' . config('app.name'))
@section('heading', __('MoMo payments'))

@section('content')
    <p class="mb-6 text-sm text-slate-400">{{ __('Review MoMo transaction ID claims when manual verification is required.') }}</p>

    <div class="mb-6 flex flex-wrap gap-2 text-sm">
        <a href="{{ route('admin.momo-payments.index') }}" class="rounded-lg px-3 py-1.5 {{ $currentStatus === '' ? 'bg-[#FFD700]/20 text-[#FFD700]' : 'bg-white/5 text-slate-300' }}">{{ __('All') }}</a>
        <a href="{{ route('admin.momo-payments.index', ['status' => 'pending']) }}" class="rounded-lg px-3 py-1.5 {{ $currentStatus === 'pending' ? 'bg-[#FFD700]/20 text-[#FFD700]' : 'bg-white/5 text-slate-300' }}">
            {{ __('Pending') }}
            @if ($pendingCount > 0)
                <span class="ml-1 rounded-full bg-amber-500/30 px-2 text-xs text-amber-100">{{ $pendingCount }}</span>
            @endif
        </a>
        <a href="{{ route('admin.momo-payments.index', ['status' => 'approved']) }}" class="rounded-lg px-3 py-1.5 {{ $currentStatus === 'approved' ? 'bg-[#FFD700]/20 text-[#FFD700]' : 'bg-white/5 text-slate-300' }}">{{ __('Approved') }}</a>
        <a href="{{ route('admin.momo-payments.index', ['status' => 'rejected']) }}" class="rounded-lg px-3 py-1.5 {{ $currentStatus === 'rejected' ? 'bg-[#FFD700]/20 text-[#FFD700]' : 'bg-white/5 text-slate-300' }}">{{ __('Rejected') }}</a>
    </div>

    <div class="overflow-hidden rounded-xl border border-white/10 bg-[#16213E]/80">
        <table class="min-w-full divide-y divide-white/10 text-sm">
            <thead class="bg-black/20 text-left text-xs uppercase text-slate-500">
                <tr>
                    <th class="px-4 py-3">{{ __('Submitted') }}</th>
                    <th class="px-4 py-3">{{ __('Customer') }}</th>
                    <th class="px-4 py-3">{{ __('Transaction ID') }}</th>
                    <th class="px-4 py-3">{{ __('Type') }}</th>
                    <th class="px-4 py-3">{{ __('Amount') }}</th>
                    <th class="px-4 py-3">{{ __('Orders') }}</th>
                    <th class="px-4 py-3">{{ __('Status') }}</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5">
                @forelse ($submissions as $submission)
                    <tr>
                        <td class="px-4 py-3 text-slate-300">{{ $submission->created_at?->format('Y-m-d H:i') }}</td>
                        <td class="px-4 py-3 text-white">{{ $submission->user?->username }}</td>
                        <td class="px-4 py-3 font-mono text-xs text-slate-400">{{ $submission->momo_transaction_id ?? '—' }}</td>
                        <td class="px-4 py-3 text-slate-300">
                            @if ($submission->purpose === \App\Models\MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION)
                                {{ __('Agent registration') }}
                            @elseif ($submission->purpose === \App\Models\MomoPaymentSubmission::PURPOSE_WALLET_TOPUP)
                                {{ __('Wallet top-up') }}
                            @else
                                {{ __('Shop order') }}
                            @endif
                        </td>
                        <td class="px-4 py-3 font-medium text-[#FFD700]">{{ number_format((float) $submission->amount, 2) }} GHS</td>
                        <td class="px-4 py-3 text-slate-300">{{ $submission->orders->count() }}</td>
                        <td class="px-4 py-3 capitalize text-slate-300">{{ $submission->status }}</td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route('admin.momo-payments.show', $submission) }}" class="text-[#FFD700] hover:underline">{{ __('Review') }}</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-8 text-center text-slate-500">{{ __('No MoMo submissions yet.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $submissions->links() }}</div>
@endsection