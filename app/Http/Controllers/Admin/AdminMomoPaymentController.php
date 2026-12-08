<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MomoPaymentSubmission;
use App\Models\Role;
use App\Services\MomoCheckoutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

final class AdminMomoPaymentController extends Controller
{
    public function __construct(
        private readonly MomoCheckoutService $momoCheckoutService,
    ) {}

    public function index(Request $request): View
    {
        abort_unless($request->user()->role?->slug === Role::SLUG_SUPPLIER, 403);

        $status = $request->string('status')->toString();
        $query = MomoPaymentSubmission::query()
            ->with(['user', 'orders'])
            ->latest();

        if (in_array($status, [MomoPaymentSubmission::STATUS_PENDING, MomoPaymentSubmission::STATUS_APPROVED, MomoPaymentSubmission::STATUS_REJECTED], true)) {
            $query->where('status', $status);
        }

        $submissions = $query->paginate(20)->withQueryString();

        return view('admin.momo-payments.index', [
            'submissions' => $submissions,
            'currentStatus' => $status,
            'pendingCount' => MomoPaymentSubmission::query()->where('status', MomoPaymentSubmission::STATUS_PENDING)->count(),
        ]);
    }

    public function show(Request $request, MomoPaymentSubmission $momoPayment): View
    {
        abort_unless($request->user()->role?->slug === Role::SLUG_SUPPLIER, 403);

        $momoPayment->load(['user', 'orders.bundlePackage', 'reviewer']);

        return view('admin.momo-payments.show', [
            'submission' => $momoPayment,
        ]);
    }

    public function approve(Request $request, MomoPaymentSubmission $momoPayment): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === Role::SLUG_SUPPLIER, 403);

        try {
            $this->momoCheckoutService->approve($momoPayment, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['momo' => $e->getMessage()]);
        }

        $message = match ($momoPayment->purpose) {
            MomoPaymentSubmission::PURPOSE_AGENT_REGISTRATION => __('Registration payment verified. The agent is now pending approval — you can approve them on their profile.'),
            MomoPaymentSubmission::PURPOSE_WALLET_TOPUP => __('Payment verified. The customer’s wallet has been credited.'),
            default => __('Payment verified. Linked orders can now be fulfilled.'),
        };

        return redirect()
            ->route('admin.momo-payments.show', $momoPayment)
            ->with('status', $message);
    }

    public function reject(Request $request, MomoPaymentSubmission $momoPayment): RedirectResponse
    {
        abort_unless($request->user()->role?->slug === Role::SLUG_SUPPLIER, 403);

        $data = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->momoCheckoutService->reject(
                $momoPayment,
                $request->user(),
                $data['rejection_reason'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['momo' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.momo-payments.index', ['status' => MomoPaymentSubmission::STATUS_PENDING])
            ->with('status', __('Payment rejected. Linked orders were cancelled.'));
    }
}