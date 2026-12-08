<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientBalanceException;
use App\Models\PaystackTransaction;
use App\Models\User;
use App\Models\WalletLedger;
use App\Services\AgentShopCheckoutService;
use App\Services\AgentShopRegistrationPaymentService;
use App\Services\MomoCheckoutService;
use App\Services\PaystackService;
use App\Services\WalletService;
use App\Support\PaystackChargeMetadata;
use App\Support\AgentMomoNumber;
use App\Support\PaystackPlatformPolicy;
use App\Support\PaystackPaymentPurpose;
use App\Support\PaystackVerifyAmount;
use App\Support\TransactionReceipt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class WalletController extends Controller
{
    public function __construct(
        private readonly WalletService $walletService,
        private readonly PaystackService $paystackService,
        private readonly AgentShopRegistrationPaymentService $agentShopRegistrationPaymentService,
        private readonly AgentShopCheckoutService $agentShopCheckoutService,
        private readonly MomoCheckoutService $momoCheckoutService,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user()->loadMissing(['wallet', 'role', 'agent']);

        $ledger = WalletLedger::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate(15);

        $fundsViaAgent = $user->fundsWalletViaAgent();
        $agentMomoNumber = null;
        if ($fundsViaAgent && $user->agent !== null) {
            $agentMomoNumber = AgentMomoNumber::forAgent($user->agent);
        }

        return view('wallet.index', [
            'wallet' => $user->wallet,
            'ledger' => $ledger,
            'fundsViaAgent' => $fundsViaAgent,
            'agentMomoNumber' => $agentMomoNumber,
            'agentShopName' => $user->agent?->shop_name ?? $user->agent?->name,
            'paystackTopupEnabled' => PaystackPlatformPolicy::isEnabled(),
            'momoTopupEnabled' => PaystackPlatformPolicy::momoPaymentsEnabled(),
            'platformMomoNumber' => PaystackPlatformPolicy::manualMomoNumber(),
            'momoPaymentCaution' => PaystackPlatformPolicy::paymentCaution(),
        ]);
    }

    public function claimMomoTopup(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:10000'],
            'momo_transaction_id' => ['required', 'string', 'min:6', 'max:64'],
        ]);

        $user = $request->user();

        try {
            $submission = $this->momoCheckoutService->claimWalletTopup(
                $user,
                (string) $data['amount'],
                (string) $data['momo_transaction_id'],
            );
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['momo_transaction_id' => $e->getMessage()]);
        }

        $message = $submission->status === \App\Models\MomoPaymentSubmission::STATUS_APPROVED
            ? __('Wallet credited from your MoMo payment.')
            : __('Claim submitted. Your wallet will be credited after verification.');

        return redirect()->route('wallet.index')->with('status', $message);
    }

    public function initializeTopup(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:10000'],
        ]);

        $user = $request->user()->loadMissing('role');

        if ($user->fundsWalletViaAgent()) {
            return back()->withErrors([
                'amount' => __('Paystack top-up is not available for buyers linked to an agent. Send mobile money to your agent using the number on your wallet page, put your username in the reference, then your agent will credit your wallet.'),
            ]);
        }

        if (! PaystackPlatformPolicy::isEnabled()) {
            return back()->withErrors([
                'amount' => __('Paystack top-up is disabled. Send MoMo to the platform number on this page, then claim with your Transaction ID below.'),
            ]);
        }

        try {
            $init = $this->paystackService->initializePayment($user, (float) $data['amount']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['amount' => $e->getMessage()]);
        }

        $reference = $init['reference'];

        PaystackTransaction::query()->updateOrCreate(
            ['reference' => $reference],
            [
                'user_id' => $user->id,
                'amount' => $data['amount'],
                'status' => 'pending',
                'channel' => null,
                'paid_at' => null,
                'metadata' => [
                    'kind' => PaystackPaymentPurpose::WALLET_TOPUP,
                    'initialized_at' => now()->toIso8601String(),
                ],
            ],
        );

        $request->session()->put('wallet_topup', [
            'reference' => $reference,
            'user_id' => $user->id,
        ]);

        return redirect()->away($init['authorization_url']);
    }

    public function callback(Request $request): RedirectResponse
    {
        $reference = $this->paystackReferenceFromRequest($request);

        if ($reference === '') {
            return $this->paystackRedirectForUser($request)->withErrors(['paystack' => __('Missing payment reference.')]);
        }

        try {
            $data = $this->paystackService->verifyPayment($reference);
        } catch (RuntimeException $e) {
            return $this->paystackRedirectForUser($request)->withErrors(['paystack' => $e->getMessage()]);
        }

        if (strtolower((string) ($data['status'] ?? '')) !== 'success') {
            return $this->paystackRedirectForUser($request)->withErrors(['paystack' => __('Payment was not successful.')]);
        }

        $txn = PaystackTransaction::query()->where('reference', $reference)->first();
        $purpose = PaystackPaymentPurpose::resolve($txn, $data);

        if ($purpose === PaystackPaymentPurpose::AGENT_SHOP_REGISTRATION) {
            return redirect()->route('register.agent-fee.callback', [
                'reference' => $reference,
                'trxref' => $reference,
            ]);
        }

        if ($purpose === PaystackPaymentPurpose::AGENT_SHOP_ORDER) {
            return redirect()->route('buyer.orders.paystack.callback', [
                'reference' => $reference,
                'trxref' => $reference,
            ]);
        }

        $userId = (int) ($txn?->user_id ?? PaystackChargeMetadata::fromChargeData($data)['user_id'] ?? 0);
        if ($userId <= 0) {
            return $this->paystackRedirectForUser($request)->withErrors(['paystack' => __('This payment could not be linked to an account.')]);
        }

        $authUser = $request->user();
        if ($authUser !== null && (int) $authUser->id !== $userId) {
            return $this->paystackRedirectForUser($request)->withErrors(['paystack' => __('Payment does not match this account.')]);
        }

        $session = $request->session()->get('wallet_topup');
        if (is_array($session) && $authUser !== null) {
            $sessionRef = (string) ($session['reference'] ?? '');
            $sessionUid = (int) ($session['user_id'] ?? 0);
            if ($sessionRef !== '' && ($sessionRef !== $reference || $sessionUid !== $userId)) {
                return $this->paystackRedirectForUser($request)->withErrors(['paystack' => __('This payment session is invalid or expired.')]);
            }
        }

        try {
            $ledger = $this->applyWalletTopupFromPaystack($userId, $reference, $data);
        } catch (Throwable $e) {
            Log::error('Wallet topup callback failed', ['reference' => $reference, 'exception' => $e]);

            return $this->paystackRedirectForUser($request)->withErrors(['paystack' => __('Could not complete wallet credit. Support has been notified.')]);
        }

        $request->session()->forget('wallet_topup');

        $message = __('Wallet topped up successfully.');

        if ($authUser !== null) {
            $redirect = redirect()->route('wallet.index')->with('status', $message);

            if ($ledger !== null) {
                $redirect->with('transaction_receipt', TransactionReceipt::fromWalletLedger($ledger));
            }

            return $redirect;
        }

        return redirect()->route('login')->with('status', $message.' '.__('Sign in to view your balance.'));
    }

    public function webhook(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $signature = (string) $request->header('X-Paystack-Signature', '');

        if (! $this->paystackService->validateWebhook($raw, $signature)) {
            return response()->json(['message' => 'Invalid signature'], 400);
        }

        $payload = $request->json()->all();

        if (($payload['event'] ?? '') !== 'charge.success') {
            return response()->json([], 200);
        }

        $data = $payload['data'] ?? [];
        $reference = (string) ($data['reference'] ?? '');

        if ($reference === '') {
            return response()->json([], 200);
        }

        $txn = PaystackTransaction::query()->where('reference', $reference)->first();
        $purpose = PaystackPaymentPurpose::resolve($txn, $data);

        try {
            if ($purpose === PaystackPaymentPurpose::AGENT_SHOP_REGISTRATION) {
                $userId = (int) ($txn?->user_id ?? PaystackChargeMetadata::fromChargeData($data)['user_id'] ?? 0);
                if ($userId <= 0) {
                    Log::warning('paystack_webhook_agent_registration_missing_user', ['reference' => $reference]);

                    return response()->json([], 200);
                }
                $amountGhs = PaystackVerifyAmount::ghsFromVerifyData($data);
                $this->agentShopRegistrationPaymentService->completeSuccessfulPayment($userId, $reference, $amountGhs, $data);
            } elseif ($purpose === PaystackPaymentPurpose::AGENT_SHOP_ORDER) {
                $userId = (int) ($txn?->user_id ?? PaystackChargeMetadata::fromChargeData($data)['user_id'] ?? 0);
                if ($userId <= 0) {
                    Log::warning('paystack_webhook_agent_shop_order_missing_user', ['reference' => $reference]);

                    return response()->json([], 200);
                }
                $this->agentShopCheckoutService->completePaystackCheckout($userId, $reference, $data);
            } elseif ($purpose === PaystackPaymentPurpose::WALLET_TOPUP) {
                $userId = (int) ($txn?->user_id ?? PaystackChargeMetadata::fromChargeData($data)['user_id'] ?? 0);
                if ($userId <= 0) {
                    Log::warning('paystack_webhook_wallet_topup_missing_user', ['reference' => $reference]);

                    return response()->json([], 200);
                }
                $this->applyWalletTopupFromPaystack($userId, $reference, $data);
            } else {
                Log::warning('paystack_webhook_unknown_purpose', ['reference' => $reference, 'purpose' => $purpose]);
            }
        } catch (Throwable $e) {
            Log::error('Paystack webhook processing failed', ['reference' => $reference, 'exception' => $e]);

            return response()->json(['message' => 'Processing error'], 500);
        }

        return response()->json([], 200);
    }

    public function adminCredit(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $ref = 'admin_credit_'.uniqid('', true);

        $ledger = $this->walletService->credit(
            (int) $data['user_id'],
            $data['amount'],
            'ADMIN_CREDIT',
            $ref,
            $data['note'] ?? null,
        );

        return back()
            ->with('status', __('Wallet credited.'))
            ->with('transaction_receipt', TransactionReceipt::fromWalletLedger($ledger));
    }

    public function adminDebit(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $ref = 'admin_debit_'.uniqid('', true);

        try {
            $ledger = $this->walletService->debit(
                (int) $data['user_id'],
                $data['amount'],
                'ADMIN_DEBIT',
                $ref,
                $data['note'] ?? null,
            );
        } catch (InsufficientBalanceException $e) {
            return back()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()
            ->with('status', __('Wallet debited.'))
            ->with('transaction_receipt', TransactionReceipt::fromWalletLedger($ledger));
    }

    /**
     * Credits a user wallet from a verified Paystack charge. Never used for agent registration fees.
     *
     * @param  array<string, mixed>  $verifyData
     */
    private function applyWalletTopupFromPaystack(int $userId, string $reference, array $verifyData): ?WalletLedger
    {
        $txn = PaystackTransaction::query()->where('reference', $reference)->first();
        if (PaystackPaymentPurpose::resolve($txn, $verifyData) === PaystackPaymentPurpose::AGENT_SHOP_REGISTRATION) {
            Log::warning('paystack_wallet_topup_blocked_registration_payment', [
                'user_id' => $userId,
                'reference' => $reference,
            ]);

            throw new RuntimeException('This Paystack payment is an agent registration fee, not a wallet top-up.');
        }

        $target = User::query()->with('role')->find($userId);
        if ($target !== null && $target->fundsWalletViaAgent()) {
            Log::warning('paystack_wallet_credit_refused_agent_linked_buyer', [
                'user_id' => $userId,
                'reference' => $reference,
            ]);

            return null;
        }

        $creditGhs = $txn !== null
            ? PaystackVerifyAmount::creditGhsFromInitializedPayment($txn->amount, $verifyData)
            : PaystackVerifyAmount::ghsFromVerifyData($verifyData);

        return DB::transaction(function () use ($userId, $reference, $creditGhs, $verifyData): ?WalletLedger {
            $txn = PaystackTransaction::query()->where('reference', $reference)->lockForUpdate()->first();

            if ($txn !== null && PaystackPaymentPurpose::storedKind($txn) === PaystackPaymentPurpose::AGENT_SHOP_REGISTRATION) {
                return null;
            }

            if ($txn !== null && $txn->status === 'success' && PaystackPaymentPurpose::storedKind($txn) === PaystackPaymentPurpose::WALLET_TOPUP) {
                return WalletLedger::query()
                    ->where('user_id', $userId)
                    ->where('reference', $reference)
                    ->where('source', 'PAYSTACK')
                    ->where('type', 'CREDIT')
                    ->latest('id')
                    ->first();
            }

            $existingLedger = WalletLedger::query()
                ->where('user_id', $userId)
                ->where('reference', $reference)
                ->where('source', 'PAYSTACK')
                ->where('type', 'CREDIT')
                ->first();

            if ($existingLedger !== null) {
                if ($txn !== null && $txn->status !== 'success') {
                    $txn->fill([
                        'status' => 'success',
                        'channel' => isset($verifyData['channel']) ? (string) $verifyData['channel'] : $txn->channel,
                        'paid_at' => isset($verifyData['paid_at']) ? Carbon::parse($verifyData['paid_at']) : now(),
                        'metadata' => PaystackPaymentPurpose::metadataAfterSuccess(
                            PaystackPaymentPurpose::WALLET_TOPUP,
                            $verifyData,
                            $txn,
                        ),
                    ]);
                    $txn->save();
                }

                return $existingLedger;
            }

            $ledger = $this->walletService->credit($userId, $creditGhs, 'PAYSTACK', $reference, null);

            PaystackTransaction::query()->updateOrCreate(
                ['reference' => $reference],
                [
                    'user_id' => $userId,
                    'amount' => $creditGhs,
                    'status' => 'success',
                    'channel' => isset($verifyData['channel']) ? (string) $verifyData['channel'] : null,
                    'paid_at' => isset($verifyData['paid_at']) ? Carbon::parse($verifyData['paid_at']) : now(),
                    'metadata' => PaystackPaymentPurpose::metadataAfterSuccess(
                        PaystackPaymentPurpose::WALLET_TOPUP,
                        $verifyData,
                        $txn,
                    ),
                ],
            );

            return $ledger;
        });
    }

    private function paystackReferenceFromRequest(Request $request): string
    {
        return (string) (
            $request->query('reference')
            ?? $request->query('trxref')
            ?? $request->input('reference')
            ?? $request->input('trxref')
            ?? ''
        );
    }

    private function paystackRedirectForUser(Request $request): RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('wallet.index');
        }

        return redirect()->route('login');
    }
}
