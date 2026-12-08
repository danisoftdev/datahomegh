<?php

namespace App\Http\Controllers\Agent;

use App\Exceptions\InsufficientBalanceException;
use App\Http\Controllers\Controller;
use App\Models\MomoPaymentSubmission;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentShopCheckoutService;
use App\Services\MomoCheckoutService;
use App\Services\OrderService;
use App\Support\BundleCatalog;
use App\Support\OrderCartItemsValidator;
use App\Support\PaystackPlatformPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class AgentCheckoutController extends Controller
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly AgentShopCheckoutService $agentShopCheckoutService,
        private readonly MomoCheckoutService $momoCheckoutService,
    ) {}

    public function create(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->canAccessAgentArea(), 403);

        $networks = ['MTN', 'Telecel', 'AirtelTigo', 'MTN_AFA'];
        $bundles = BundleCatalog::forUser($user);

        $bundlesJson = $bundles->map(function ($b) use ($user): array {
            return [
                'id' => $b->id,
                'network' => $b->network,
                'package_kind' => $b->package_kind ?? 'data',
                'order_network' => $b->isMtnAfaRegistration() ? 'MTN_AFA' : $b->network,
                'name' => $b->name,
                'size_label' => $b->size_label,
                'price' => $this->orderService->priceForBuyer($user, $b),
            ];
        })->values()->all();

        $user->loadMissing('wallet');
        $walletBalance = $user->wallet !== null ? (string) $user->wallet->balance : '0.00';

        return view('agent.orders.create', [
            'networks' => $networks,
            'networkLabels' => [
                'MTN' => 'MTN',
                'Telecel' => 'Telecel',
                'AirtelTigo' => 'AirtelTigo',
                'MTN_AFA' => __('MTN AFA'),
            ],
            'bundlesJson' => $bundlesJson,
            'walletBalance' => $walletBalance,
            'paystackEnabled' => PaystackPlatformPolicy::isEnabled(),
            'momoEnabled' => PaystackPlatformPolicy::momoPaymentsEnabled(),
            'manualMomoNumber' => PaystackPlatformPolicy::manualMomoNumber(),
            'momoPaymentCaution' => PaystackPlatformPolicy::paymentCaution(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->canAccessAgentArea(), 403);

        $catalog = BundleCatalog::forUser($user);
        $result = OrderCartItemsValidator::validate($request, $user, $catalog);

        if (! $result['ok']) {
            return back()->withInput()->withErrors($result['errors']);
        }

        $method = (string) $request->input('payment_method', 'wallet');

        if ($method === 'paystack') {
            if (! PaystackPlatformPolicy::isEnabled()) {
                return back()->withInput()->withErrors(['order' => __('Paystack is turned off. Choose another payment method.')]);
            }

            try {
                $init = $this->agentShopCheckoutService->initializePaystackCheckout($user, $result['lines']);
            } catch (InvalidArgumentException $e) {
                return back()->withInput()->withErrors(['order' => $e->getMessage()]);
            }

            $request->session()->put('agent_shop_checkout', [
                'reference' => $init['reference'],
                'user_id' => $user->id,
            ]);

            $authorizationUrl = trim((string) ($init['authorization_url'] ?? ''));
            if ($authorizationUrl === '') {
                return back()->withInput()->withErrors([
                    'order' => __('Paystack did not return a payment page. Please try again or contact support.'),
                ]);
            }

            return redirect()->away($authorizationUrl);
        }

        if ($method === 'momo') {
            if (! PaystackPlatformPolicy::momoPaymentsEnabled()) {
                return back()->withInput()->withErrors(['order' => __('Mobile Money is turned off. Choose another payment method.')]);
            }

            $request->validate([
                'momo_transaction_id' => ['required', 'string', 'min:6', 'max:64'],
            ]);

            try {
                $submission = $this->momoCheckoutService->placeAgentShopOrderWithClaim(
                    $user,
                    $result['lines'],
                    (string) $request->input('momo_transaction_id'),
                );
            } catch (InvalidArgumentException $e) {
                return back()->withInput()->withErrors(['momo_transaction_id' => $e->getMessage()]);
            }

            $message = $submission->status === MomoPaymentSubmission::STATUS_APPROVED
                ? __('Order placed. Your MoMo payment was claimed and the order is processing.')
                : __('Order submitted. We will process it after your MoMo payment is verified.');

            return redirect()->route('agent.orders.index')->with('status', $message);
        }

        try {
            $orders = $this->orderService->placeOrders($user->id, $result['lines']);
        } catch (InsufficientBalanceException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['order' => $e->getMessage()]);
        }

        $message = $orders->count() > 1
            ? __(':count orders placed.', ['count' => $orders->count()])
            : __('Order placed.');

        return redirect()->route('agent.orders.index')->with('status', $message);
    }
}
