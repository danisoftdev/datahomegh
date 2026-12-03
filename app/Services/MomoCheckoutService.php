<?php

namespace App\Services;

use App\Models\MomoPaymentSubmission;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

final class MomoCheckoutService
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly DataPackageFulfillmentService $dataPackageFulfillmentService,
        private readonly NotificationService $notificationService,
        private readonly AgentShopRegistrationPaymentService $registrationPaymentService,
    ) {}

    /**
     * @param  list<array{network: string, phone_number: string, bundle_package_id: int, afa_registration?: array<string, mixed>|null}>  $lines
     */
    public function placeAgentShopOrderWithReceipt(User $buyer, array $lines, UploadedFile $receipt): MomoPaymentSubmission
    {
        if (! \App\Support\AgentShopBuyerPolicy::isAgentShopBuyer($buyer)) {
            throw new InvalidArgumentException(__('Manual MoMo checkout is only for buyers linked to an agent shop.'));
        }

        $total = $this->orderService->estimateCheckoutTotal($buyer->id, $lines);
        if (bccomp($total, '0', 2) <= 0) {
            throw new InvalidArgumentException(__('Checkout total must be greater than zero.'));
        }

        $receiptPath = $receipt->store('momo-receipts', 'public');

        return DB::transaction(function () use ($buyer, $lines, $total, $receiptPath): MomoPaymentSubmission {
            $submission = MomoPaymentSubmission::query()->create([
                'user_id' => $buyer->id,
                'purpose' => MomoPaymentSubmission::PURPOSE_AGENT_SHOP_ORDER,
                'amount' => $total,
                'receipt_path' => $receiptPath,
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

            $submission->load(['user', 'orders.bundlePackage']);
            $this->notificationService->notifySuppliersMomoPaymentPending($submission);

            return $submission->fresh(['orders']);
        });
    }

    public function submitAgentRegistrationReceipt(User $agent, UploadedFile $receipt): MomoPaymentSubmission
    {
        $agent->loadMissing('role');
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
            throw new InvalidArgumentException(__('A registration receipt is already awaiting verification.'));
        }

        $receiptPath = $receipt->store('momo-receipts', 'public');

        $submission = MomoPaymentSubmission::query()->create([
            'user_id' => $agent->id,
            'purpose' => MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION,
            'amount' => $fee,
            'receipt_path' => $receiptPath,
            'status' => MomoPaymentSubmission::STATUS_PENDING,
            'metadata' => [
                'kind' => MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION,
                'submitted_at' => now()->toIso8601String(),
            ],
        ]);

        $this->notificationService->notifySuppliersMomoPaymentPending($submission);

        return $submission;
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

            $locked->status = MomoPaymentSubmission::STATUS_APPROVED;
            $locked->reviewed_by_user_id = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->save();

            if ($locked->purpose === MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION) {
                $agent = User::query()->whereKey($locked->user_id)->firstOrFail();
                $this->registrationPaymentService->completeFromMomoSubmission($agent);

                return;
            }

            $orders = Order::query()
                ->where('momo_payment_submission_id', $locked->id)
                ->where('status', 'PENDING')
                ->get();

            foreach ($orders as $order) {
                $this->dataPackageFulfillmentService->dispatchAfterOrderPlaced($order->fresh(['bundlePackage']));
            }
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
}