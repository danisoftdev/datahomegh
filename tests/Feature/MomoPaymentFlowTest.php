<?php

namespace Tests\Feature;

use App\Models\BundlePackage;
use App\Models\MomoPaymentSubmission;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MomoPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('public');
        PlatformSetting::set(PlatformSetting::KEY_PAYSTACK_PAYMENTS_ENABLED, '0');
        PlatformSetting::set(PlatformSetting::KEY_MANUAL_MOMO_NUMBER, '0244999888');
    }

    public function test_paystack_initialize_blocked_when_platform_paystack_disabled(): void
    {
        $buyer = $this->platformBuyer();

        $this->actingAs($buyer)->post(route('wallet.topup.initialize'), ['amount' => 10])
            ->assertRedirect()
            ->assertSessionHasErrors('amount');
    }

    public function test_agent_shop_buyer_submits_momo_receipt_creates_pending_submission(): void
    {
        [$agent, $buyer, $bundle] = $this->agentShopFixtures();

        $buyer->update(['paystack_checkout_only' => true]);

        $file = UploadedFile::fake()->create('receipt.png', 100, 'image/png');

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
            'momo_receipt' => $file,
        ])->assertRedirect(route('buyer.orders.index'));

        $submission = MomoPaymentSubmission::query()->first();
        $this->assertNotNull($submission);
        $this->assertSame(MomoPaymentSubmission::STATUS_PENDING, $submission->status);

        $order = Order::query()->where('user_id', $buyer->id)->first();
        $this->assertSame('momo', $order->payment_method);
        $this->assertTrue($order->awaitsMomoVerification());
    }

    public function test_agent_registration_uses_momo_when_paystack_off(): void
    {
        PlatformSetting::set(PlatformSetting::KEY_AGENT_SHOP_REGISTRATION_FEE_GHS, '25.00');

        $agentRole = Role::query()->where('slug', Role::SLUG_AGENT)->firstOrFail();

        $response = $this->post(route('register'), [
            'account_type' => 'agent',
            'username' => 'newagentmomo',
            'name' => 'New Agent',
            'email' => 'newagent@example.com',
            'phone' => '0244111333',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'shop_name' => 'MoMo Shop',
        ]);

        $response->assertRedirect(route('register.agent-fee.momo'));

        $user = User::query()->where('username', 'newagentmomo')->first();
        $this->assertNotNull($user);
        $this->assertSame('pending_payment', $user->status);

        $this->withSession(['agent_shop_registration_momo' => ['user_id' => $user->id]])
            ->post(route('register.agent-fee.momo.submit'), [
                'momo_receipt' => UploadedFile::fake()->create('reg.png', 100, 'image/png'),
            ])
            ->assertRedirect(route('login'));

        $this->assertSame(1, MomoPaymentSubmission::query()
            ->where('user_id', $user->id)
            ->where('purpose', MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION)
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
            'receipt_path' => 'momo-receipts/test.png',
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
            'momo_receipt' => UploadedFile::fake()->create('receipt.png', 100, 'image/png'),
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