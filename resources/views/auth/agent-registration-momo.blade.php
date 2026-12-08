@extends('layouts.auth')

@section('title', __('Pay registration fee with MoMo') . ' — ' . config('app.name'))

@section('content')
    <div class="w-full max-w-md rounded-2xl border border-white/10 bg-[#16213E]/80 p-8 shadow-xl backdrop-blur-sm">
        <h1 class="mb-2 text-center text-2xl font-bold tracking-tight text-white">{{ __('Pay your shop registration fee') }}</h1>
        <p class="mb-4 text-center text-sm text-slate-400">
            {{ __('Send exactly :amount GHS to the platform Mobile Money number, then enter the Transaction ID from your payment SMS.', ['amount' => number_format((float) $feeGhs, 2)]) }}
        </p>

        @if ($momoNumber)
            <p class="mb-2 text-center text-xs uppercase tracking-wide text-slate-500">{{ __('MoMo number') }}</p>
            <p class="mb-4 text-center font-mono text-2xl font-bold text-[#FFD700]">{{ $momoNumber }}</p>
        @endif

        <p class="mb-6 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm text-amber-100">{{ $caution }}</p>

        <p class="mb-4 text-xs text-slate-500">{{ __('Reserved shop code') }}: <span class="font-mono text-white">{{ $agent->shop_slug }}</span></p>

        @if ($errors->any())
            <ul class="mb-4 list-inside list-disc text-sm text-red-300">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <form method="post" action="{{ route('register.agent-fee.momo.submit') }}" class="space-y-5">
            @csrf
            <div>
                <label class="mb-1.5 block text-sm font-medium text-slate-300">{{ __('MoMo Transaction ID') }}</label>
                <input type="text" name="momo_transaction_id" value="{{ old('momo_transaction_id') }}" required autocomplete="off" class="w-full rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 font-mono text-white focus:border-[#FFD700]/50 focus:outline-none" placeholder="{{ __('From your payment SMS') }}" />
            </div>
            <button type="submit" class="w-full rounded-lg bg-[#FFD700] px-4 py-3 text-sm font-semibold text-[#1A1A2E] hover:brightness-95">
                {{ __('Claim payment') }}
            </button>
        </form>

        <p class="mt-6 text-center text-sm text-slate-400">
            <a href="{{ route('login') }}" class="font-medium text-[#FFD700] hover:underline">{{ __('Back to log in') }}</a>
        </p>
    </div>
@endsection