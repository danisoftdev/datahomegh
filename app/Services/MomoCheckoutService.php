<?php

namespace App\Services;

use App\Models\MomoPaymentSubmission;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\User;
use App\Support\MomoTransactionId;
use App\Support\PaystackPlatformPolicy;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class MomoCheckoutService
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly DataPackageFulfillmentService $dataPackageFulfillmentService,
        private readonly NotificationService $notificationService,
        private readonly AgentShopRegistrationPaymentService $registrationPaymentService,
        private readonly WalletService $walletService,
    ) {}

    /**
     * @param  list<array{network: string, phone_number: string, bundle_package_id: int, afa_registration?: array<string, mixed>|null}>  $lines
     */
    public function placeAgentShopOrderWithClaim(User $buyer, array $lines, string $momoTransactionId): MomoPaymentSubmission
    {
        if (! PaystackPlatformPolicy::momoPaymentsEnabled()) {
            throw new InvalidArgumentException(__('Mobile Money payments are turned off.'));
        }

        if (! \App\Support\AgentShopBuyerPolicy::isAgentShopBuyer($buyer)) {
            throw new InvalidArgumentException(__('Manual MoMo checkout is only for buyers linked to an agent shop.'));
        }

        $total = $this->orderService->estimateCheckoutTotal($buyer->id, $lines);
        if (bccomp($total, '0', 2) <= 0) {
            throw new InvalidArgumentException(__('Checkout total must be greater than zero.'));
        }

        $transactionId = $this->assertClaimableTransactionId($momoTransactionId);

        return DB::transaction(function () use ($buyer, $lines, $total, $transactionId): MomoPaymentSubmission {
            $submission = MomoPaymentSubmission::query()->create([
                'user_id' => $buyer->id,
                'purpose' => MomoPaymentSubmission::PURPOSE_AGENT_SHOP_ORDER,
                'amount' => $total,
                'momo_transaction_id' => $transactionId,
                'receipt_path' => '',
                'status' => MomoPaymentSubmission::STATUS_PENDING,
                'metadata' => [
                    'lines' => $lines,
                    'submitted_at' => now()->toIso8601String(),
                ],
            ]);

            $this->orderService->placeOrders($buyer->id, $lines, [
                'payment_method' => 'momo',
                'skip_wallet_debit' => true,
                'momo_payment_submission_id' => $submission->id,
                'skip_fulfillment_dispatch' => true,
            ]);

            return $this->finalizeClaim($submission);
        });
    }

    public function submitAgentRegistrationClaim(User $agent, string $momoTransactionId): MomoPaymentSubmission
    {
        $agent->loadMissing('role');
        if (! PaystackPlatformPolicy::momoPaymentsEnabled()) {
            throw new InvalidArgumentException(__('Mobile Money payments are turned off.'));
        }

        if ($agent->role?->slug !== Role::SLUG_AGENT || $agent->status !== 'pending_payment') {
            throw new InvalidArgumentException(__('This account is not awaiting agent registration payment.'));
        }

        $fee = PlatformSetting::agentShopRegistrationFeeGhs();
        if ($fee === null) {
            throw new InvalidArgumentException(__('Registration fee is not configured.'));
        }

        $pendingExists = MomoPaymentSubmission::query()
            ->where('user_id', $agent->id)
            ->where('purpose', MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION)
            ->where('status', MomoPaymentSubmission::STATUS_PENDING)
            ->exists();

        if ($pendingExists) {
            throw new InvalidArgumentException(__('A registration claim is already awaiting verification.'));
        }

        $transactionId = $this->assertClaimableTransactionId($momoTransactionId);

        $submission = MomoPaymentSubmission::query()->create([
            'user_id' => $agent->id,
            'purpose' => MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION,
            'amount' => $fee,
            'momo_transaction_id' => $transactionId,
            'receipt_path' => '',
            'status' => MomoPaymentSubmission::STATUS_PENDING,
            'metadata' => [
                'kind' => MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION,
                'submitted_at' => now()->toIso8601String(),
            ],
        ]);

        return $this->finalizeClaim($submission);
    }

    public function claimWalletTopup(User $user, string $amountGhs, string $momoTransactionId): MomoPaymentSubmission
    {
        if ($user->fundsWalletViaAgent()) {
            throw new InvalidArgumentException(__('Use your agent’s MoMo number to fund your wallet.'));
        }

        if (! PaystackPlatformPolicy::momoPaymentsEnabled()) {
            throw new InvalidArgumentException(__('Mobile Money top-up is turned off.'));
        }

        $amount = number_format((float) $amountGhs, 2, '.', '');
        if (bccomp($amount, '1', 2) < 0 || bccomp($amount, '10000', 2) > 0) {
            throw new InvalidArgumentException(__('Amount must be between 1 and 10,000 GHS.'));
        }

        $transactionId = $this->assertClaimableTransactionId($momoTransactionId);

        $submission = MomoPaymentSubmission::query()->create([
            'user_id' => $user->id,
            'purpose' => MomoPaymentSubmission::PURPOSE_WALLET_TOPUP,
            'amount' => $amount,
            'momo_transaction_id' => $transactionId,
            'receipt_path' => '',
            'status' => MomoPaymentSubmission::STATUS_PENDING,
            'metadata' => [
                'submitted_at' => now()->toIso8601String(),
            ],
        ]);

        return $this->finalizeClaim($submission);
    }

    public function approve(MomoPaymentSubmission $submission, User $reviewer): void
    {
        if (! $submission->isPending()) {
            throw new InvalidArgumentException(__('This payment was already reviewed.'));
        }

        DB::transaction(function () use ($submission, $reviewer): void {
            /** @var MomoPaymentSubmission $locked */
            $locked = MomoPaymentSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw new InvalidArgumentException(__('This payment was already reviewed.'));
            }

            $this->applyApproval($locked, $reviewer);
        });
    }

    public function reject(MomoPaymentSubmission $submission, User $reviewer, ?string $reason = null): void
    {
        if (! $submission->isPending()) {
            throw new InvalidArgumentException(__('This payment was already reviewed.'));
        }

        DB::transaction(function () use ($submission, $reviewer, $reason): void {
            /** @var MomoPaymentSubmission $locked */
            $locked = MomoPaymentSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw new InvalidArgumentException(__('This payment was already reviewed.'));
            }

            $locked->status = MomoPaymentSubmission::STATUS_REJECTED;
            $locked->reviewed_by_user_id = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->rejection_reason = $reason;
            $locked->save();

            if ($locked->purpose === MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION) {
                return;
            }

            if ($locked->purpose === MomoPaymentSubmission::PURPOSE_WALLET_TOPUP) {
                return;
            }

            $orders = Order::query()
                ->where('momo_payment_submission_id', $locked->id)
                ->where('status', 'PENDING')
                ->get();

            foreach ($orders as $order) {
                $this->orderService->updateStatus(
                    $order->id,
                    'REFUNDED',
                    (int) $reviewer->id,
                    $reason ?? __('MoMo payment not verified'),
                    true,
                );
            }
        });
    }

    private function finalizeClaim(MomoPaymentSubmission $submission): MomoPaymentSubmission
    {
        if (PaystackPlatformPolicy::autoApproveMomoClaims()) {
            $reviewer = $this->systemReviewer();
            if ($reviewer !== null) {
                $this->approve($submission, $reviewer);

                return $submission->fresh();
            }
        }

        $this->notificationService->notifySuppliersMomoPaymentPending($submission);

        return $submission->fresh();
    }

    private function applyApproval(MomoPaymentSubmission $locked, User $reviewer): void
    {
        $locked->status = MomoPaymentSubmission::STATUS_APPROVED;
        $locked->reviewed_by_user_id = $reviewer->id;
        $locked->reviewed_at = now();
        $locked->save();

        if ($locked->purpose === MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION) {
            $agent = User::query()->whereKey($locked->user_id)->firstOrFail();
            $this->registrationPaymentService->completeFromMomoSubmission($agent);

            return;
        }

        if ($locked->purpose === MomoPaymentSubmission::PURPOSE_WALLET_TOPUP) {
            $this->walletService->credit(
                (int) $locked->user_id,
                (string) $locked->amount,
                'MOMO_TOPUP',
                (string) ($locked->momo_transaction_id ?? $locked->id),
                __('MoMo wallet top-up (Transaction ID :id)', ['id' => $locked->momo_transaction_id]),
            );

            return;
        }

        $orders = Order::query()
            ->where('momo_payment_submission_id', $locked->id)
            ->where('status', 'PENDING')
            ->get();

        foreach ($orders as $order) {
            $this->dataPackageFulfillmentService->dispatchAfterOrderPlaced($order->fresh(['bundlePackage']));
        }
    }

    private function assertClaimableTransactionId(string $momoTransactionId): string
    {
        $transactionId = MomoTransactionId::normalize($momoTransactionId);
        if (! MomoTransactionId::isValid($transactionId)) {
            throw new InvalidArgumentException(__('Enter a valid MoMo Transaction ID from your payment SMS (at least 6 characters).'));
        }

        $taken = MomoPaymentSubmission::query()
            ->where('momo_transaction_id', $transactionId)
            ->whereIn('status', [MomoPaymentSubmission::STATUS_PENDING, MomoPaymentSubmission::STATUS_APPROVED])
            ->exists();

        if ($taken) {
            throw new InvalidArgumentException(__('This Transaction ID was already claimed. Check the ID or contact support.'));
        }

        return $transactionId;
    }

    private function systemReviewer(): ?User
    {
        return User::query()
            ->whereHas('role', fn ($q) => $q->where('slug', Role::SLUG_SUPPLIER))
            ->orderBy('id')
            ->first();
    }
}