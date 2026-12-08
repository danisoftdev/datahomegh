<?php

namespace App\Http\Controllers;

use App\Models\PaystackTransaction;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\AgentShopRegistrationPaymentService;
use App\Services\MomoCheckoutService;
use App\Services\PaystackService;
use App\Support\PaystackPlatformPolicy;
use App\Support\PaystackChargeMetadata;
use App\Support\PaystackPaymentPurpose;
use App\Support\PaystackVerifyAmount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AgentRegistrationFeeController extends Controller
{
    public function __construct(
        private readonly PaystackService $paystackService,
        private readonly AgentShopRegistrationPaymentService $registrationPaymentService,
        private readonly MomoCheckoutService $momoCheckoutService,
    ) {}

    public function showConfirmForm(): View
    {
        return view('auth.confirm-agent-registration-payment', [
            'paystackEnabled' => PaystackPlatformPolicy::isEnabled(),
        ]);
    }

    public function showMomoForm(Request $request): View|RedirectResponse
    {
        $session = $request->session()->get('agent_shop_registration_momo');
        $userId = is_array($session) ? (int) ($session['user_id'] ?? 0) : 0;

        if ($userId <= 0) {
            return redirect()->route('register')->withErrors([
                'registration' => __('Start agent registration again to pay with Mobile Money.'),
            ]);
        }

        $agent = User::query()->find($userId);
        if ($agent === null || $agent->status !== 'pending_payment') {
            $request->session()->forget('agent_shop_registration_momo');

            return redirect()->route('login')->withErrors([
                'username' => __('This registration session is no longer valid.'),
            ]);
        }

        $fee = PlatformSetting::agentShopRegistrationFeeGhs();

        return view('auth.agent-registration-momo', [
            'agent' => $agent,
            'feeGhs' => $fee,
            'momoNumber' => PaystackPlatformPolicy::manualMomoNumber(),
            'caution' => PaystackPlatformPolicy::paymentCaution(),
        ]);
    }

    public function submitMomoClaim(Request $request): RedirectResponse
    {
        $session = $request->session()->get('agent_shop_registration_momo');
        $userId = is_array($session) ? (int) ($session['user_id'] ?? 0) : 0;

        if ($userId <= 0) {
            return redirect()->route('register')->withErrors([
                'registration' => __('Start agent registration again to pay with Mobile Money.'),
            ]);
        }

        $agent = User::query()->find($userId);
        if ($agent === null || $agent->status !== 'pending_payment') {
            $request->session()->forget('agent_shop_registration_momo');

            return redirect()->route('login');
        }

        $request->validate([
            'momo_transaction_id' => ['required', 'string', 'min:6', 'max:64'],
        ]);

        try {
            $submission = $this->momoCheckoutService->submitAgentRegistrationClaim(
                $agent,
                (string) $request->input('momo_transaction_id'),
            );
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['momo_transaction_id' => $e->getMessage()]);
        }

        $request->session()->forget('agent_shop_registration_momo');

        $statusMessage = $submission->status === \App\Models\MomoPaymentSubmission::STATUS_APPROVED
            ? __('Payment claimed. Your agent application is now awaiting approval. You will receive an email when it is approved.')
            : __('Claim submitted. We will review your payment and email you when your application can be approved.');

        return redirect()->route('login')->with([
            'status' => $statusMessage,
            'agent_reserved_code' => $agent->shop_slug,
        ]);
    }

    public function callback(Request $request): RedirectResponse
    {
        $reference = (string) (
            $request->query('reference')
            ?? $request->query('trxref')
            ?? $request->input('reference')
            ?? $request->input('trxref')
            ?? ''
        );

        if ($reference === '') {
            return redirect()->route('login')->withErrors([
                'username' => __('Missing payment reference. If you completed payment, contact support with your Paystack receipt.'),
            ]);
        }

        $session = $request->session()->get('agent_shop_registration');
        $sessionRef = is_array($session) ? (string) ($session['reference'] ?? '') : '';
        $sessionUid = is_array($session) ? (int) ($session['user_id'] ?? 0) : 0;

        try {
            $data = $this->paystackService->verifyPayment($reference);
        } catch (RuntimeException $e) {
            return redirect()->route('login')->withErrors([
                'username' => $e->getMessage(),
            ]);
        }

        if (strtolower((string) ($data['status'] ?? '')) !== 'success') {
            return redirect()->route('login')->withErrors([
                'username' => __('Payment was not completed. Your agent application was not submitted for approval. You can try registering again or contact support.'),
            ]);
        }

        $txn = PaystackTransaction::query()->where('reference', $reference)->first();

        $meta = PaystackChargeMetadata::fromChargeData($data);
        $userId = (int) ($txn?->user_id ?? $meta['user_id'] ?? 0);
        $isRegistration = $txn !== null
            && PaystackPaymentPurpose::storedKind($txn) === PaystackPaymentPurpose::AGENT_SHOP_REGISTRATION;
        $isRegistration = $isRegistration || $meta['type'] === PaystackPaymentPurpose::AGENT_SHOP_REGISTRATION;

        if ($userId <= 0 || ! $isRegistration) {
            return redirect()->route('login')->withErrors([
                'username' => __('This payment could not be linked to an agent registration.'),
            ]);
        }

        if ($sessionRef !== '' && ($sessionRef !== $reference || $sessionUid !== $userId)) {
            Log::warning('agent_registration_fee_callback_session_mismatch', [
                'reference' => $reference,
                'session_reference' => $sessionRef,
                'session_user_id' => $sessionUid,
                'resolved_user_id' => $userId,
            ]);
        }

        $amountGhs = PaystackVerifyAmount::ghsFromVerifyData($data);

        try {
            $this->registrationPaymentService->completeSuccessfulPayment($userId, $reference, $amountGhs, $data);
        } catch (Throwable $e) {
            Log::error('agent_registration_fee_callback_failed', [
                'reference' => $reference,
                'user_id' => $userId,
                'exception' => $e,
            ]);

            return redirect()->route('login')->withErrors([
                'username' => __('We could not confirm your registration payment. If money left your account, contact support with reference: :ref.', ['ref' => $reference]),
            ]);
        }

        $request->session()->forget('agent_shop_registration');

        $agent = User::query()->find($userId);

        return redirect()->route('login')
            ->with('status', __('Payment received. Your agent application is now awaiting approval. You will receive an email at :email when it is approved.', ['email' => $agent?->email ?? '—']))
            ->with('agent_reserved_code', $agent?->shop_slug);
    }
}
