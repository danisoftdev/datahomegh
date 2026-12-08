@extends('layouts.agent')

@section('title', __('New order') . ' — ' . config('app.name'))
@section('heading', __('New order'))

@section('content')
    <div class="mx-auto max-w-3xl">
        <h1 class="mb-2 text-2xl font-bold text-white">{{ __('New order') }}</h1>
        <p class="mb-6 text-sm text-slate-400">{{ __('Add one or more bundles (different networks are fine). Each line needs its own recipient number. You pay once for the total from your agent wallet.') }}</p>

        <script type="application/json" id="agent-order-cart-bundles">@json($bundlesJson)</script>
        <script type="application/json" id="agent-order-cart-old-items">@json(old('items'))</script>

        <div
            class="rounded-2xl border border-white/10 bg-[#16213E]/80 p-6 shadow-xl"
            x-data="{
                bundles: JSON.parse(document.getElementById('agent-order-cart-bundles').textContent),
                walletBalance: {{ json_encode((float) $walletBalance) }},
                paystackEnabled: @json($paystackEnabled),
                momoEnabled: @json($momoEnabled),
                paymentMethod: 'wallet',
                rows: [],
                confirm: false,
                submitting: false,
                rowKey() { return 'k' + Date.now() + '_' + Math.random().toString(36).slice(2); },
                emptyRow() {
                    return {
                        _key: this.rowKey(),
                        network: '',
                        phone: '',
                        bundleId: null,
                        reg: { name: '', phone: '', ghana_card_number: '', date_of_birth: '', occupation: '', location: '' },
                    };
                },
                init() {
                    let oldItems = null;
                    try {
                        oldItems = JSON.parse(document.getElementById('agent-order-cart-old-items').textContent);
                    } catch (e) {}
                    if (Array.isArray(oldItems) && oldItems.length > 0) {
                        this.rows = oldItems.map((it) => ({
                            _key: this.rowKey(),
                            network: String(it.network || ''),
                            phone: String(it.phone_number || ''),
                            bundleId: it.bundle_package_id != null ? parseInt(it.bundle_package_id, 10) : null,
                            reg: {
                                name: String(it.afa_registration?.name || ''),
                                phone: String(it.afa_registration?.phone || it.phone_number || ''),
                                ghana_card_number: String(it.afa_registration?.ghana_card_number || ''),
                                date_of_birth: String(it.afa_registration?.date_of_birth || ''),
                                occupation: String(it.afa_registration?.occupation || ''),
                                location: String(it.afa_registration?.location || ''),
                            },
                        }));
                    } else {
                        const row = this.emptyRow();
                        const p = new URLSearchParams(window.location.search);
                        const bid = p.get('bundle_package_id');
                        if (bid) row.bundleId = parseInt(bid, 10);
                        const b = row.bundleId ? this.bundles.find(x => x.id === row.bundleId) : null;
                        if (p.get('network')) {
                            row.network = p.get('network');
                        } else if (b) {
                            row.network = (b.package_kind || 'data') === 'mtn_afa' ? 'MTN_AFA' : b.network;
                        }
                        if (p.get('phone_number')) row.phone = p.get('phone_number');
                        const preBundle = row.bundleId ? this.bundles.find((x) => x.id === row.bundleId) : null;
                        if (preBundle && (preBundle.package_kind || 'data') === 'mtn_afa' && row.phone) {
                            row.reg.phone = row.phone;
                        }
                        this.rows = [row];
                    }
                },
                addRow() {
                    if (this.rows.length >= 30) return;
                    this.rows.push(this.emptyRow());
                },
                removeRow(i) {
                    if (this.rows.length < 2) return;
                    this.rows.splice(i, 1);
                },
                filteredBundles(row) {
                    if (row.network === 'MTN_AFA') {
                        return this.bundles.filter(b => (b.package_kind || 'data') === 'mtn_afa');
                    }
                    if (!row.network) return [];
                    return this.bundles.filter(b => b.network === row.network && (b.package_kind || 'data') !== 'mtn_afa');
                },
                selectedBundle(row) {
                    return row.bundleId ? this.bundles.find(b => b.id === row.bundleId) || null : null;
                },
                needsAfa(row) {
                    const b = this.selectedBundle(row);
                    return b && (b.package_kind || 'data') === 'mtn_afa';
                },
                rowPrice(row) {
                    const b = this.selectedBundle(row);
                    return b ? parseFloat(b.price) : 0;
                },
                totalPrice() {
                    return this.rows.reduce((s, r) => s + this.rowPrice(r), 0);
                },
                hasBalance() {
                    return this.walletBalance >= this.totalPrice() && this.totalPrice() > 0;
                },
                phoneOk(p) {
                    return /^0[235][0-9]{8}$/.test(String(p || ''));
                },
                rowValid(row) {
                    if (!row.network || !this.phoneOk(row.phone) || row.bundleId === null) return false;
                    const b = this.selectedBundle(row);
                    if (!b) return false;
                    if (!this.needsAfa(row)) return true;
                    const r = row.reg;
                    return !!(String(r.name || '').trim() && this.phoneOk(r.phone)
                        && String(r.ghana_card_number || '').trim()
                        && String(r.date_of_birth || '').trim() && String(r.occupation || '').trim()
                        && String(r.location || '').trim());
                },
                allRowsValid() {
                    return this.rows.length > 0 && this.rows.every((r) => this.rowValid(r));
                },
                canSubmit() {
                    return this.confirm && this.hasBalance() && this.allRowsValid() && !this.submitting;
                },
                canSubmitPaystack() {
                    return this.confirm && this.paystackEnabled && this.totalPrice() > 0 && this.allRowsValid() && !this.submitting;
                },
                canSubmitMomo() {
                    return this.confirm && this.momoEnabled && this.totalPrice() > 0 && this.allRowsValid() && !this.submitting;
                },
            }"
            x-init="init()"
        >
            <form method="post" action="{{ route('agent.orders.store') }}" @submit="if (paymentMethod === 'paystack' ? !canSubmitPaystack() : (paymentMethod === 'momo' ? !canSubmitMomo() : !canSubmit())) { $event.preventDefault(); } else { submitting = true; }" class="space-y-8">
                <input type="hidden" name="payment_method" :value="paymentMethod" />
                @csrf

                <div class="space-y-6">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 class="text-lg font-semibold text-white">{{ __('Order lines') }}</h2>
                        <button type="button" @click="addRow()" :disabled="rows.length >= 30" class="rounded-lg border border-emerald-500/50 px-3 py-1.5 text-sm font-medium text-emerald-400 hover:bg-emerald-500/10 disabled:opacity-40">
                            {{ __('Add another bundle') }}
                        </button>
                    </div>

                    <template x-for="(row, idx) in rows" :key="row._key">
                        <div class="rounded-xl border border-white/10 bg-black/25 p-4">
                            <div class="mb-3 flex items-center justify-between gap-2">
                                <span class="text-xs font-semibold uppercase tracking-wide text-slate-500" x-text="'{{ __('Line') }} ' + (idx + 1)"></span>
                                <button type="button" x-show="rows.length > 1" @click="removeRow(idx)" class="text-xs text-red-400 hover:underline">{{ __('Remove') }}</button>
                            </div>

                            <input type="hidden" :name="'items[' + idx + '][network]'" :value="row.network" />

                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="sm:col-span-2">
                                    <label class="mb-1 block text-xs text-slate-400">{{ __('Network') }}</label>
                                    <select x-model="row.network" @change="row.bundleId = null" class="w-full rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 text-sm text-white">
                                        <option value="">{{ __('Select…') }}</option>
                                        @foreach ($networks as $net)
                                            <option value="{{ $net }}">{{ $networkLabels[$net] ?? $net }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="mb-1 block text-xs text-slate-400">{{ __('Recipient number') }}</label>
                                    <div class="flex items-stretch gap-2 rounded-lg border border-white/10 bg-[#1A1A2E] p-2">
                                        <span class="flex items-center px-2 text-lg" title="{{ __('Ghana') }}">🇬🇭</span>
                                        <input type="tel" maxlength="10" x-model="row.phone" :name="'items[' + idx + '][phone_number]'" placeholder="0XXXXXXXXX" class="min-w-0 flex-1 border-0 bg-transparent text-white placeholder:text-slate-600 focus:ring-0" />
                                    </div>
                                    <p class="mt-1 text-xs text-slate-500">{{ __('Ghana: 0 + 2, 3, or 5 + 8 digits') }}</p>
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="mb-1 block text-xs text-slate-400">{{ __('Bundle') }}</label>
                                    <select :name="'items[' + idx + '][bundle_package_id]'" x-model.number="row.bundleId" @change="if (needsAfa(row) && !String(row.reg.phone || '').trim()) { row.reg.phone = row.phone; }" :disabled="!row.network" class="w-full rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 text-sm text-white disabled:opacity-40">
                                        <option :value="null">{{ __('Select bundle…') }}</option>
                                        <template x-for="b in filteredBundles(row)" :key="b.id">
                                            <option :value="b.id" x-text="b.name + ' — ' + b.size_label + ' (' + parseFloat(b.price).toFixed(2) + ' GHS)'"></option>
                                        </template>
                                    </select>
                                    <p class="mt-1 text-xs text-amber-200" x-show="row.network && filteredBundles(row).length === 0">{{ __('No bundles for this network.') }}</p>
                                </div>
                            </div>

                            <template x-if="needsAfa(row)">
                                <div class="mt-4 space-y-3 rounded-lg border border-amber-500/30 bg-amber-500/5 p-4">
                                    <h3 class="text-sm font-semibold text-amber-200">{{ __('MTN AFA registration (this line)') }}</h3>
                                    <p class="text-xs text-slate-400">{{ __('Complete every field below before you pay. These details are required for the registration bundle.') }}</p>
                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <div class="sm:col-span-2">
                                            <label class="mb-1 block text-xs text-slate-400">{{ __('Name') }}</label>
                                            <input type="text" :name="'items[' + idx + '][afa_registration][name]'" x-model="row.reg.name" autocomplete="name" class="w-full rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 text-sm text-white" />
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="mb-1 block text-xs text-slate-400">{{ __('Number') }}</label>
                                            <div class="flex items-stretch gap-2 rounded-lg border border-white/10 bg-[#1A1A2E] p-2">
                                                <span class="flex items-center px-2 text-lg" title="{{ __('Ghana') }}">🇬🇭</span>
                                                <input type="tel" maxlength="10" :name="'items[' + idx + '][afa_registration][phone]'" x-model="row.reg.phone" placeholder="0XXXXXXXXX" class="min-w-0 flex-1 border-0 bg-transparent text-sm text-white placeholder:text-slate-600 focus:ring-0" />
                                            </div>
                                            <p class="mt-1 text-xs text-slate-500">{{ __('Ghana: 0 + 2, 3, or 5 + 8 digits') }}</p>
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="mb-1 block text-xs text-slate-400">{{ __('Ghana Card number') }}</label>
                                            <input type="text" :name="'items[' + idx + '][afa_registration][ghana_card_number]'" x-model="row.reg.ghana_card_number" autocomplete="off" class="w-full rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 text-sm text-white" />
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="mb-1 block text-xs text-slate-400">{{ __('Date of birth') }}</label>
                                            <input type="date" :name="'items[' + idx + '][afa_registration][date_of_birth]'" x-model="row.reg.date_of_birth" class="w-full rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 text-sm text-white" />
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="mb-1 block text-xs text-slate-400">{{ __('Occupation') }}</label>
                                            <input type="text" :name="'items[' + idx + '][afa_registration][occupation]'" x-model="row.reg.occupation" class="w-full rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 text-sm text-white" />
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="mb-1 block text-xs text-slate-400">{{ __('Location') }}</label>
                                            <input type="text" :name="'items[' + idx + '][afa_registration][location]'" x-model="row.reg.location" class="w-full rounded-lg border border-white/10 bg-[#1A1A2E] px-3 py-2 text-sm text-white" />
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>

                <div class="space-y-4 rounded-xl border border-white/10 bg-black/20 p-4">
                    <h2 class="text-lg font-semibold text-white">{{ __('Review & pay once') }}</h2>
                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between border-b border-white/10 pb-2">
                            <dt class="text-slate-500">{{ __('Lines') }}</dt>
                            <dd class="font-medium text-white" x-text="rows.length"></dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">{{ __('Total') }}</dt>
                            <dd class="text-lg font-bold text-emerald-400"><span x-text="totalPrice().toFixed(2)"></span> GHS</dd>
                        </div>
                        <div class="flex justify-between pt-1">
                            <dt class="text-slate-500">{{ __('Your balance') }}</dt>
                            <dd class="font-medium" :class="hasBalance() ? 'text-emerald-400' : 'text-red-400'" x-text="walletBalance.toFixed(2) + ' GHS'"></dd>
                        </div>
                    </dl>

                    <template x-if="!hasBalance() && totalPrice() > 0">
                        <p class="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-200">{{ __('Insufficient balance for this total. Add funds before continuing.') }}</p>
                    </template>

                    <template x-if="totalPrice() <= 0">
                        <p class="text-sm text-amber-200">{{ __('Complete each line with network, recipient number, and bundle.') }}</p>
                    </template>

                    <template x-if="rows.some((r) => needsAfa(r)) && !allRowsValid()">
                        <p class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm text-amber-100">{{ __('For MTN AFA lines, fill Name, Number, Ghana Card number, date of birth, occupation, and location before paying.') }}</p>
                    </template>

                    <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-white/10 bg-black/30 p-4">
                        <input type="checkbox" name="confirm" value="1" x-model="confirm" class="mt-1 size-4 rounded border-white/20 text-emerald-500" />
                        <span class="text-sm text-slate-300">{{ __('I confirm these orders. Charges apply for the full total immediately. Each recipient number is correct for its bundle.') }}</span>
                    </label>

                    <template x-if="momoEnabled && totalPrice() > 0">
                        <div class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-50">
                            <p class="font-semibold text-emerald-200">{{ __('Pay with Mobile Money') }}</p>
                            @if (! empty($manualMomoNumber))
                                <p class="mt-2 font-mono text-lg font-bold text-white">{{ $manualMomoNumber }}</p>
                            @endif
                            <p class="mt-2 text-slate-200">{{ $momoPaymentCaution }}</p>
                            <label class="mt-4 block">
                                <span class="mb-1 block text-slate-300">{{ __('MoMo Transaction ID') }}</span>
                                <input type="text" name="momo_transaction_id" value="{{ old('momo_transaction_id') }}" autocomplete="off" x-bind:required="paymentMethod === 'momo'" class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 font-mono text-sm text-white" placeholder="{{ __('From your payment SMS') }}" />
                            </label>
                            @error('momo_transaction_id')<p class="mt-1 text-red-300">{{ $message }}</p>@enderror
                        </div>
                    </template>

                    <div class="flex flex-wrap gap-3">
                        <button type="submit" @click="paymentMethod = 'wallet'" :disabled="!canSubmit()" class="inline-flex min-w-48 items-center justify-center gap-2 rounded-lg bg-emerald-500 px-6 py-3 text-sm font-bold text-[#0f0f1a] disabled:opacity-40">
                            <span x-text="submitting && paymentMethod === 'wallet' ? '{{ __('Placing…') }}' : '{{ __('Pay from wallet') }}'"></span>
                        </button>
                        <button type="submit" x-show="paystackEnabled" @click="paymentMethod = 'paystack'" :disabled="!canSubmitPaystack()" class="inline-flex min-w-48 items-center justify-center gap-2 rounded-lg border border-[#FFD700] bg-transparent px-6 py-3 text-sm font-bold text-[#FFD700] disabled:opacity-40">
                            <span x-text="submitting && paymentMethod === 'paystack' ? '{{ __('Redirecting…') }}' : '{{ __('Pay with Paystack') }}'"></span>
                        </button>
                        <button type="submit" x-show="momoEnabled" @click="paymentMethod = 'momo'" :disabled="!canSubmitMomo()" class="inline-flex min-w-48 items-center justify-center gap-2 rounded-lg border border-emerald-400 bg-emerald-500/10 px-6 py-3 text-sm font-bold text-emerald-200 disabled:opacity-40">
                            <span x-text="submitting && paymentMethod === 'momo' ? '{{ __('Submitting…') }}' : '{{ __('Pay with Mobile Money') }}'"></span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
@endsection
