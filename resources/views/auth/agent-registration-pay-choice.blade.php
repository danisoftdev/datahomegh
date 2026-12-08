@extends('layouts.auth')

@section('title', __('Choose how to pay') . ' — ' . config('app.name'))

@section('content')
    <div class="w-full max-w-md rounded-2xl border border-white/10 bg-[#16213E]/80 p-8 shadow-xl backdrop-blur-sm">
        <h1 class="mb-2 text-center text-2xl font-bold tracking-tight text-white">{{ __('Pay your shop registration fee') }}</h1>
        <p class="mb-6 text-center text-sm text-slate-400">
            {{ __('Choose how to pay :amount GHS. Your application is sent for approval after payment.', ['amount' => number_format((float) $feeGhs, 2)]) }}
        </p>

        @if ($errors->any())
            <ul class="mb-4 list-inside list-disc text-sm text-red-300">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <div class="space-y-3">
            @if (! empty($paystackEnabled))
                <form method="post" action="{{ route('register.agent-fee.paystack') }}">
                    @csrf
                    <button type="submit" class="w-full rounded-lg bg-[#FFD700] px-4 py-3 text-sm font-semibold text-[#1A1A2E] hover:brightness-95">
                        {{ __('Pay with Paystack') }}
                    </button>
                </form>
            @endif
            @if (! empty($momoEnabled))
                <form method="post" action="{{ route('register.agent-fee.momo.start') }}">
                    @csrf
                    <button type="submit" class="w-full rounded-lg border border-emerald-400 bg-emerald-500/10 px-4 py-3 text-sm font-semibold text-emerald-100 hover:bg-emerald-500/20">
                        {{ __('Pay with Mobile Money') }}
                    </button>
                </form>
            @endif
        </div>

        <p class="mt-6 text-center text-sm text-slate-400">
            <a href="{{ route('login') }}" class="font-medium text-[#FFD700] hover:underline">{{ __('Back to log in') }}</a>
        </p>
    </div>
@endsection