<?php

namespace Tests\Feature;

use App\Models\BundlePackage;
use App\Models\MomoPaymentSubmission;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MomoPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        PlatformSetting::set(PlatformSetting::KEY_PAYSTACK_PAYMENTS_ENABLED, '0');
        PlatformSetting::set(PlatformSetting::KEY_MANUAL_MOMO_NUMBER, '0244999888');
        PlatformSetting::set(PlatformSetting::KEY_MOMO_AUTO_APPROVE_CLAIMS, '0');
    }

    public function test_paystack_initialize_blocked_when_platform_paystack_disabled(): void
    {
        $buyer = $this->platformBuyer();

        $this->actingAs($buyer)->post(route('wallet.topup.initialize'), ['amount' => 10])
            ->assertRedirect()
            ->assertSessionHasErrors('amount');
    }

    public function test_wallet_shows_paystack_and_momo_when_both_enabled(): void
    {
        PlatformSetting::set(PlatformSetting::KEY_PAYSTACK_PAYMENTS_ENABLED, '1');
        PlatformSetting::set(PlatformSetting::KEY_MOMO_PAYMENTS_ENABLED, '1');

        $buyer = $this->platformBuyer();

        $this->actingAs($buyer)->get(route('wallet.index'))
            ->assertOk()
            ->assertSee('Add funds with Paystack', false)
            ->assertSee('Claim MoMo top-up', false)
            ->assertSee('name="momo_transaction_id"', false);
    }

    public function test_wallet_momo_claim_auto_credits_when_auto_approve_on(): void
    {
        PlatformSetting::set(PlatformSetting::KEY_MOMO_AUTO_APPROVE_CLAIMS, '1');
        $this->supplier();

        $buyer = $this->platformBuyer();

        $this->actingAs($buyer)->post(route('wallet.momo.claim'), [
            'amount' => 25,
            'momo_transaction_id' => 'TXN12345678',
        ])->assertRedirect(route('wallet.index'));

        $submission = MomoPaymentSubmission::query()->first();
        $this->assertNotNull($submission);
        $this->assertSame(MomoPaymentSubmission::STATUS_APPROVED, $submission->status);
        $this->assertSame(MomoPaymentSubmission::PURPOSE_WALLET_TOPUP, $submission->purpose);

        $this->assertSame('75.00', $buyer->wallet->fresh()->balance);
        $this->assertTrue(WalletLedger::query()
            ->where('user_id', $buyer->id)
            ->where('source', 'MOMO_TOPUP')
            ->where('reference', 'TXN12345678')
            ->exists());
    }

    public function test_agent_shop_buyer_submits_momo_claim_creates_pending_submission(): void
    {
        [$agent, $buyer, $bundle] = $this->agentShopFixtures();

        $buyer->update(['paystack_checkout_only' => true]);

        $this->actingAs($buyer)->post(route('buyer.orders.store'), [
            'confirm' => true,
            'payment_method' => 'momo',
            'items' => [
                [
                    'network' => 'MTN',
                    'phone_number' => '0244123456',
                    'bundle_package_id' => $bundle->id,
                ],
            ],
            'momo_transaction_id' => 'ORDERCLAIM99',
        ])->assertRedirect(route('buyer.orders.index'));

        $submission = MomoPaymentSubmission::query()->first();
        $this->assertNotNull($submission);
        $this->assertSame('ORDERCLAIM99', $submission->momo_transaction_id);
        $this->assertSame(MomoPaymentSubmission::STATUS_PENDING, $submission->status);

        $order = Order::query()->where('user_id', $buyer->id)->first();
        $this->assertSame('momo', $order->payment_method);
        $this->assertTrue($order->awaitsMomoVerification());
    }

    public function test_agent_registration_uses_momo_claim_when_paystack_off(): void
    {
        PlatformSetting::set(PlatformSetting::KEY_AGENT_SHOP_REGISTRATION_FEE_GHS, '25.00');

        $this->post(route('register'), [
            'account_type' => 'agent',
            'username' => 'newagentmomo',
            'name' => 'New Agent',
            'email' => 'newagent@example.com',
            'phone' => '0244111333',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'shop_name' => 'MoMo Shop',
        ])->assertRedirect(route('register.agent-fee.momo'));

        $user = User::query()->where('username', 'newagentmomo')->first();
        $this->assertNotNull($user);
        $this->assertSame('pending_payment', $user->status);

        $this->withSession(['agent_shop_registration_momo' => ['user_id' => $user->id]])
            ->post(route('register.agent-fee.momo.submit'), [
                'momo_transaction_id' => 'REGFEE123456',
            ])
            ->assertRedirect(route('login'));

        $this->assertSame(1, MomoPaymentSubmission::query()
            ->where('user_id', $user->id)
            ->where('purpose', MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION)
            ->where('momo_transaction_id', 'REGFEE123456')
            ->count());
    }

    public function test_admin_approves_agent_registration_momo_moves_to_pending(): void
    {
        PlatformSetting::set(PlatformSetting::KEY_AGENT_SHOP_REGISTRATION_FEE_GHS, '25.00');

        $agentRole = Role::query()->where('slug', Role::SLUG_AGENT)->firstOrFail();
        $supplier = $this->supplier();

        $agent = User::factory()->create([
            'role_id' => $agentRole->id,
            'status' => 'pending_payment',
            'shop_slug' => 'pending-momo',
        ]);

        $submission = MomoPaymentSubmission::query()->create([
            'user_id' => $agent->id,
            'purpose' => MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION,
            'amount' => '25.00',
            'momo_transaction_id' => 'ADMINREG01',
            'receipt_path' => '',
            'status' => MomoPaymentSubmission::STATUS_PENDING,
        ]);

        $this->actingAs($supplier)->post(route('admin.momo-payments.approve', $submission))
            ->assertRedirect();

        $this->assertSame('pending', $agent->fresh()->status);
        $this->assertSame(MomoPaymentSubmission::STATUS_APPROVED, $submission->fresh()->status);
    }

    public function test_buyer_checkout_uses_agent_momo_number_when_set(): void
    {
        [$agent, $buyer, $bundle] = $this->agentShopFixtures();
        $agent->update(['momo_number' => '0244777666']);
        $buyer->update(['paystack_checkout_only' => true]);

        $this->actingAs($buyer)->get(route('buyer.orders.create'))
            ->assertOk()
            ->assertSee('0244777666');
    }

    public function test_admin_approves_momo_payment_and_can_dispatch(): void
    {
        [$agent, $buyer, $bundle] = $this->agentShopFixtures();
        $supplier = $this->supplier();

        $buyer->update(['paystack_checkout_only' => true]);

        $this->actingAs($buyer)->post(route('buyer.orders.store'), [
            'confirm' => true,
            'payment_method' => 'momo',
            'items' => [
                [
                    'network' => 'MTN',
                    'phone_number' => '0244123456',
                    'bundle_package_id' => $bundle->id,
                ],
            ],
            'momo_transaction_id' => 'DISPATCHCLAIM1',
        ]);

        $submission = MomoPaymentSubmission::query()->firstOrFail();
        $order = Order::query()->where('momo_payment_submission_id', $submission->id)->firstOrFail();

        $this->actingAs($supplier)->post(route('admin.momo-payments.approve', $submission))
            ->assertRedirect();

        $submission->refresh();
        $this->assertSame(MomoPaymentSubmission::STATUS_APPROVED, $submission->status);
        $this->assertFalse($order->fresh()->awaitsMomoVerification());

        $this->actingAs($supplier)->post(route('admin.orders.dispatch-to-provider', $order))
            ->assertRedirect();
    }

    public function test_momo_checkout_works_while_paystack_is_also_on(): void
    {
        PlatformSetting::set(PlatformSetting::KEY_PAYSTACK_PAYMENTS_ENABLED, '1');
        PlatformSetting::set(PlatformSetting::KEY_MOMO_PAYMENTS_ENABLED, '1');

        [$agent, $buyer, $bundle] = $this->agentShopFixtures();
        $buyer->update(['paystack_checkout_only' => true]);

        $this->actingAs($buyer)->get(route('buyer.orders.create'))
            ->assertOk()
            ->assertSee('Pay with Paystack', false)
            ->assertSee('Pay with Mobile Money', false);

        $this->actingAs($buyer)->post(route('buyer.orders.store'), [
            'confirm' => true,
            'payment_method' => 'momo',
            'items' => [
                [
                    'network' => 'MTN',
                    'phone_number' => '0244123456',
                    'bundle_package_id' => $bundle->id,
                ],
            ],
            'momo_transaction_id' => 'BOTHON123456',
        ])->assertRedirect(route('buyer.orders.index'));

        $this->assertSame('momo', Order::query()->where('user_id', $buyer->id)->first()?->payment_method);
    }

    public function test_momo_checkout_rejected_when_momo_toggle_off(): void
    {
        PlatformSetting::set(PlatformSetting::KEY_MOMO_PAYMENTS_ENABLED, '0');

        [$agent, $buyer, $bundle] = $this->agentShopFixtures();
        $buyer->update(['paystack_checkout_only' => true]);

        $this->actingAs($buyer)->post(route('buyer.orders.store'), [
            'confirm' => true,
            'payment_method' => 'momo',
            'items' => [
                [
                    'network' => 'MTN',
                    'phone_number' => '0244123456',
                    'bundle_package_id' => $bundle->id,
                ],
            ],
            'momo_transaction_id' => 'OFFTOGGLE1',
        ])->assertRedirect()->assertSessionHasErrors('order');

        $this->assertSame(0, Order::query()->where('user_id', $buyer->id)->count());
    }

    public function test_agent_registration_offers_both_methods_when_both_enabled(): void
    {
        PlatformSetting::set(PlatformSetting::KEY_PAYSTACK_PAYMENTS_ENABLED, '1');
        PlatformSetting::set(PlatformSetting::KEY_MOMO_PAYMENTS_ENABLED, '1');
        PlatformSetting::set(PlatformSetting::KEY_AGENT_SHOP_REGISTRATION_FEE_GHS, '25.00');

        $this->post(route('register'), [
            'account_type' => 'agent',
            'username' => 'chooseagent',
            'name' => 'Choose Agent',
            'email' => 'chooseagent@example.com',
            'phone' => '0244111444',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'shop_name' => 'Choice Shop',
        ])->assertRedirect(route('register.agent-fee.choose'));

        $this->get(route('register.agent-fee.choose'))
            ->assertOk()
            ->assertSee('Pay with Paystack', false)
            ->assertSee('Pay with Mobile Money', false);
    }

    public function test_duplicate_transaction_id_is_rejected(): void
    {
        [$agent, $buyer, $bundle] = $this->agentShopFixtures();
        $buyer->update(['paystack_checkout_only' => true]);

        $payload = [
            'confirm' => true,
            'payment_method' => 'momo',
            'items' => [
                [
                    'network' => 'MTN',
                    'phone_number' => '0244123456',
                    'bundle_package_id' => $bundle->id,
                ],
            ],
            'momo_transaction_id' => 'DUPLICATE01',
        ];

        $this->actingAs($buyer)->post(route('buyer.orders.store'), $payload)->assertRedirect();

        $this->actingAs($buyer)->post(route('buyer.orders.store'), $payload)
            ->assertRedirect()
            ->assertSessionHasErrors('momo_transaction_id');
    }

    private function supplier(): User
    {
        $role = Role::query()->where('slug', Role::SLUG_SUPPLIER)->firstOrFail();

        return User::factory()->create([
            'role_id' => $role->id,
            'status' => 'active',
            'phone' => '0244111222',
        ]);
    }

    private function platformBuyer(): User
    {
        $role = Role::query()->where('slug', Role::SLUG_BUYER)->firstOrFail();
        $buyer = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        Wallet::query()->create(['user_id' => $buyer->id, 'balance' => '50.00', 'is_frozen' => false]);

        return $buyer;
    }

    /**
     * @return array{0: User, 1: User, 2: BundlePackage}
     */
    private function agentShopFixtures(): array
    {
        $agentRole = Role::query()->where('slug', Role::SLUG_AGENT)->firstOrFail();
        $buyerRole = Role::query()->where('slug', Role::SLUG_BUYER)->firstOrFail();

        $agent = User::factory()->create([
            'role_id' => $agentRole->id,
            'status' => 'active',
            'shop_slug' => 'momo-shop',
        ]);

        $buyer = User::factory()->create([
            'role_id' => $buyerRole->id,
            'status' => 'active',
            'agent_id' => $agent->id,
        ]);

        Wallet::query()->create(['user_id' => $buyer->id, 'balance' => '0.00', 'is_frozen' => false]);

        $bundle = BundlePackage::query()->create([
            'agent_id' => $agent->id,
            'network' => 'MTN',
            'package_kind' => 'data',
            'name' => 'Agent bundle',
            'size_label' => '1GB',
            'internal_cost' => '5.00',
            'stock_count' => 10,
            'is_available' => true,
        ]);

        return [$agent, $buyer, $bundle];
    }
}