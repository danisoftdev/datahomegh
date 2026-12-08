<?php

namespace App\Http\Controllers;

use App\Models\PaystackTransaction;
use App\Models\PlatformSetting;
use App\Support\PaystackPlatformPolicy;
use App\Models\Role;
use App\Models\User;
use App\Models\Wallet;
use App\Services\PaystackService;
use App\Support\AgentRegistrationShopCode;
use App\Support\PaystackPaymentPurpose;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class AuthController extends Controller
{
    public function __construct(
        private readonly PaystackService $paystackService,
    ) {}

    public function showRegisterForm(Request $request, ?string $agentSlug = null): View
    {
        $agentSlug = $agentSlug !== null && $agentSlug !== ''
            ? $agentSlug
            : (string) $request->query('agent', '');

        $agent = null;

        if ($agentSlug !== '') {
            $agent = User::query()
                ->where('shop_slug', $agentSlug)
                ->where('status', 'active')
                ->whereHas('role', fn ($q) => $q->where('slug', Role::SLUG_AGENT))
                ->first();
        }

        return view('auth.register', [
            'agent' => $agent,
            'agentShopRegistrationFeeGhs' => PlatformSetting::agentShopRegistrationFeeGhs(),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $buyerRole = Role::query()->where('slug', Role::SLUG_BUYER)->firstOrFail();
        $agentRole = Role::query()->where('slug', Role::SLUG_AGENT)->firstOrFail();

        $viaAgentShop = $request->boolean('via_agent_shop');

        $accountTypeForRules = $viaAgentShop
            ? 'buyer'
            : (string) $request->input('account_type', 'buyer');
        if (! in_array($accountTypeForRules, ['buyer', 'agent'], true)) {
            $accountTypeForRules = 'buyer';
        }

        $emailRules = $accountTypeForRules === 'agent'
            ? ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class, 'email')]
            : ['nullable', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class, 'email')];

        $nameRules = $accountTypeForRules === 'agent'
            ? ['required', 'string', 'max:100']
            : ['nullable', 'string', 'max:100'];

        $validator = Validator::make($request->all(), [
            'account_type' => $viaAgentShop
                ? ['sometimes', 'nullable', 'in:buyer,agent']
                : ['required', 'in:buyer,agent'],
            'username' => ['required', 'string', 'max:50', 'alpha_dash', Rule::unique(User::class, 'username')],
            'name' => $nameRules,
            'email' => $emailRules,
            'phone' => ['required', 'string', 'regex:/^0\d{9}$/'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'agent_slug' => ['nullable', 'string', 'max:255'],
            'shop_name' => [Rule::requiredIf($accountTypeForRules === 'agent'), 'nullable', 'string', 'max:255'],
        ]);

        $validator->after(function ($validator) use ($request, $accountTypeForRules): void {
            if ($accountTypeForRules === 'agent') {
                return;
            }

            $slug = $request->input('agent_slug');
            if (! $slug) {
                return;
            }

            $exists = User::query()
                ->where('shop_slug', $slug)
                ->where('status', 'active')
                ->whereHas('role', fn ($q) => $q->where('slug', Role::SLUG_AGENT))
                ->exists();

            if (! $exists) {
                $validator->errors()->add('agent_slug', __('The selected agent shop is invalid.'));
            }
        });

        $data = $validator->validate();

        $accountType = $viaAgentShop ? 'buyer' : (string) ($data['account_type'] ?? 'buyer');
        if (! in_array($accountType, ['buyer', 'agent'], true)) {
            $accountType = 'buyer';
        }

        $linkedAgent = null;
        if ($accountType === 'buyer' && ! empty($data['agent_slug'])) {
            $linkedAgent = User::query()
                ->where('shop_slug', $data['agent_slug'])
                ->where('status', 'active')
                ->whereHas('role', fn ($q) => $q->where('slug', Role::SLUG_AGENT))
                ->first();
        }

        $roleId = $accountType === 'agent' ? $agentRole->id : $buyerRole->id;
        $status = $accountType === 'agent' ? 'pending_payment' : 'active';

        if ($accountType === 'agent') {
            $feeGhs = PlatformSetting::agentShopRegistrationFeeGhs();
            if ($feeGhs === null) {
                return back()
                    ->withErrors([
                        'registration' => __('Agent registration is temporarily unavailable because the administrator has not set a valid shop link fee (greater than zero). Please try again later.'),
                    ])
                    ->withInput();
            }
        }

        $user = DB::transaction(function () use ($data, $roleId, $status, $linkedAgent, $accountType) {
            $displayName = trim((string) ($data['name'] ?? ''));
            if ($displayName === '') {
                $displayName = $data['username'];
            }

            $reservedShopSlug = $accountType === 'agent' ? AgentRegistrationShopCode::generateUnique() : null;

            $user = User::query()->create([
                'username' => $data['username'],
                'name' => $displayName,
                'email' => ! empty($data['email']) ? $data['email'] : null,
                'phone' => $data['phone'],
                'password' => $data['password'],
                'role_id' => $roleId,
                'agent_id' => $accountType === 'buyer' ? $linkedAgent?->id : null,
                'shop_name' => $accountType === 'agent' ? ($data['shop_name'] ?? null) : null,
                'shop_slug' => $reservedShopSlug,
                'status' => $status,
            ]);

            Wallet::query()->create([
                'user_id' => $user->id,
                'balance' => 0,
                'is_frozen' => false,
            ]);

            return $user;
        });

        if ($accountType === 'agent') {
            $feeGhs = PlatformSetting::agentShopRegistrationFeeGhs();
            if ($feeGhs === null) {
                $user->forceDelete();

                return back()
                    ->withErrors([
                        'registration' => __('Agent registration is temporarily unavailable because the administrator has not set a valid shop link fee (greater than zero). Please try again later.'),
                    ])
                    ->withInput();
            }

            $paystackOn = PaystackPlatformPolicy::isEnabled();
            $momoOn = PaystackPlatformPolicy::momoPaymentsEnabled();

            if (! $paystackOn && ! $momoOn) {
                $user->forceDelete();

                return back()
                    ->withErrors([
                        'registration' => __('Registration payment is turned off. Please try again later or contact support.'),
                    ])
                    ->withInput();
            }

            if ($paystackOn && $momoOn) {
                $request->session()->put('agent_shop_registration_choice', [
                    'user_id' => $user->id,
                ]);

                return redirect()->route('register.agent-fee.choose');
            }

            if (! $paystackOn) {
                if (PaystackPlatformPolicy::manualMomoNumber() === null) {
                    $user->forceDelete();

                    return back()
                        ->withErrors([
                            'registration' => __('Mobile Money number is not configured yet. Please try again later or contact support.'),
                        ])
                        ->withInput();
                }

                $request->session()->put('agent_shop_registration_momo', [
                    'user_id' => $user->id,
                ]);

                return redirect()->route('register.agent-fee.momo');
            }

            return $this->redirectNewAgentToPaystack($request, $user, (float) $feeGhs);
        }

        Auth::login($user);

        return redirect()->route('buyer.dashboard')
            ->with('status', __('Welcome! Your account is ready.'));
    }

    public function showAgentPaymentChoice(Request $request): View|RedirectResponse
    {
        $userId = $this->pendingAgentIdFromSession($request, 'agent_shop_registration_choice');
        if ($userId === null) {
            return redirect()->route('register')->withErrors([
                'registration' => __('Start agent registration again to choose how to pay.'),
            ]);
        }

        $agent = User::query()->find($userId);
        $fee = PlatformSetting::agentShopRegistrationFeeGhs();

        return view('auth.agent-registration-pay-choice', [
            'agent' => $agent,
            'feeGhs' => $fee,
            'paystackEnabled' => PaystackPlatformPolicy::isEnabled(),
            'momoEnabled' => PaystackPlatformPolicy::momoPaymentsEnabled(),
        ]);
    }

    public function startAgentPaystack(Request $request): RedirectResponse
    {
        $userId = $this->pendingAgentIdFromSession($request, 'agent_shop_registration_choice')
            ?? $this->pendingAgentIdFromSession($request, 'agent_shop_registration');

        if ($userId === null) {
            return redirect()->route('register')->withErrors([
                'registration' => __('Start agent registration again to pay with Paystack.'),
            ]);
        }

        $agent = User::query()->find($userId);
        if ($agent === null || $agent->status !== 'pending_payment') {
            return redirect()->route('register');
        }

        if (! PaystackPlatformPolicy::isEnabled()) {
            return back()->withErrors(['registration' => __('Paystack is turned off.')]);
        }

        $fee = PlatformSetting::agentShopRegistrationFeeGhs();
        if ($fee === null) {
            return back()->withErrors(['registration' => __('Registration fee is not configured.')]);
        }

        return $this->redirectNewAgentToPaystack($request, $agent, (float) $fee, false);
    }

    public function startAgentMomo(Request $request): RedirectResponse
    {
        $userId = $this->pendingAgentIdFromSession($request, 'agent_shop_registration_choice');
        if ($userId === null) {
            return redirect()->route('register');
        }

        if (! PaystackPlatformPolicy::momoPaymentsEnabled()) {
            return back()->withErrors(['registration' => __('Mobile Money is turned off.')]);
        }

        if (PaystackPlatformPolicy::manualMomoNumber() === null) {
            return back()->withErrors([
                'registration' => __('Mobile Money number is not configured yet. Please try again later or contact support.'),
            ]);
        }

        $request->session()->put('agent_shop_registration_momo', [
            'user_id' => $userId,
        ]);

        return redirect()->route('register.agent-fee.momo');
    }

    public function showLoginForm(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        if (! Auth::attempt([
            'username' => $credentials['username'],
            'password' => $credentials['password'],
        ], $request->boolean('remember'))) {
            return back()->withErrors([
                'username' => __('These credentials do not match our records.'),
            ])->onlyInput('username');
        }

        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::user();
        $user->loadMissing('role');

        if ($user->status === 'declined') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()->withErrors([
                'username' => __('Your agent application was not approved.'),
            ])->onlyInput('username');
        }

        if ($user->status === 'pending_payment') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $paystackOn = PaystackPlatformPolicy::isEnabled();
            $momoOn = PaystackPlatformPolicy::momoPaymentsEnabled();
            $message = match (true) {
                $paystackOn && $momoOn => __('Complete your shop registration payment with Paystack or Mobile Money. Your application is not submitted until payment succeeds.'),
                $paystackOn => __('Complete your shop link registration payment on Paystack, or register again. Your application is not submitted for approval until payment succeeds.'),
                $momoOn => __('Complete your registration fee by sending MoMo and claiming the Transaction ID. Your application is not submitted for approval until payment is claimed.'),
                default => __('Registration payment is turned off. Contact support.'),
            };

            return back()->withErrors([
                'username' => $message,
            ])->onlyInput('username');
        }

        if ($user->status !== 'active') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()->withErrors([
                'username' => __('Your account is not active yet.'),
            ])->onlyInput('username');
        }

        if (! $user->role || ! $user->role->is_enabled) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()->withErrors([
                'username' => __('Your role is disabled. Contact support.'),
            ])->onlyInput('username');
        }

        return redirect()->intended($this->dashboardPathForUser($user));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function pendingApproval(): View
    {
        return view('auth.pending', [
            'whatsappUrl' => config('datahomegh.admin_whatsapp_url'),
        ]);
    }

    private function dashboardPathForUser(User $user): string
    {
        if ($user->isSupplier()) {
            return route('admin.dashboard', [], false);
        }

        if ($user->canAccessAgentArea()) {
            return route('agent.dashboard', [], false);
        }

        if ($user->canAccessBuyerArea()) {
            return route('buyer.dashboard', [], false);
        }

        return '/';
    }

    private function pendingAgentIdFromSession(Request $request, string $key): ?int
    {
        $session = $request->session()->get($key);
        $userId = is_array($session) ? (int) ($session['user_id'] ?? 0) : 0;

        return $userId > 0 ? $userId : null;
    }

    private function redirectNewAgentToPaystack(Request $request, User $user, float $feeGhs, bool $deleteUserOnFailure = true): RedirectResponse
    {
        try {
            $init = $this->paystackService->initializePayment($user, $feeGhs, [
                'callback_url' => route('register.agent-fee.callback', [], true),
                'metadata' => [
                    'type' => 'agent_shop_registration',
                ],
            ]);
        } catch (RuntimeException $e) {
            if ($deleteUserOnFailure) {
                $user->forceDelete();
            }

            return back()->withErrors(['registration' => $e->getMessage()])->withInput();
        }

        if (trim($init['authorization_url'] ?? '') === '') {
            if ($deleteUserOnFailure) {
                $user->forceDelete();
            }

            return back()
                ->withErrors(['registration' => __('Payment could not be started. Please try again later.')])
                ->withInput();
        }

        PaystackTransaction::query()->updateOrCreate(
            ['reference' => $init['reference']],
            [
                'user_id' => $user->id,
                'amount' => $feeGhs,
                'status' => 'pending',
                'channel' => null,
                'paid_at' => null,
                'metadata' => [
                    'kind' => PaystackPaymentPurpose::AGENT_SHOP_REGISTRATION,
                    'initialized_at' => now()->toIso8601String(),
                ],
            ],
        );

        $request->session()->put('agent_shop_registration', [
            'reference' => $init['reference'],
            'user_id' => $user->id,
        ]);

        return redirect()->away($init['authorization_url']);
    }
}
