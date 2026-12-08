<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\User;

final class PaystackPlatformPolicy
{
    public static function isEnabled(): bool
    {
        $raw = trim((string) (PlatformSetting::get(PlatformSetting::KEY_PAYSTACK_PAYMENTS_ENABLED, '1') ?? '1'));

        return self::isOn($raw);
    }

    /**
     * Independent of Paystack. If the admin has never saved this switch, MoMo stays on only
     * while Paystack is off (the previous behaviour).
     */
    public static function momoPaymentsEnabled(): bool
    {
        $stored = PlatformSetting::get(PlatformSetting::KEY_MOMO_PAYMENTS_ENABLED, null);
        if ($stored === null) {
            return ! self::isEnabled();
        }

        return self::isOn(trim($stored));
    }

    private static function isOn(string $raw): bool
    {
        return $raw !== '0' && strtolower($raw) !== 'false' && strtolower($raw) !== 'off';
    }

    public static function manualMomoNumber(): ?string
    {
        $fromSetting = trim((string) (PlatformSetting::get(PlatformSetting::KEY_MANUAL_MOMO_NUMBER, '') ?? ''));
        if ($fromSetting !== '') {
            return $fromSetting;
        }

        $supplier = User::query()
            ->whereHas('role', fn ($q) => $q->where('slug', Role::SLUG_SUPPLIER))
            ->orderBy('id')
            ->first();

        if ($supplier === null) {
            return null;
        }

        $phone = trim((string) ($supplier->phone ?? ''));

        return $phone !== '' ? $phone : null;
    }

    public static function paymentCaution(): string
    {
        $custom = trim((string) (PlatformSetting::get(PlatformSetting::KEY_MANUAL_MOMO_CAUTION, '') ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        return __('Send the exact amount to the MoMo number below. Then enter the Transaction ID from your MoMo SMS and tap Claim — your wallet or order is processed automatically.');
    }

    public static function autoApproveMomoClaims(): bool
    {
        $raw = trim((string) (PlatformSetting::get(PlatformSetting::KEY_MOMO_AUTO_APPROVE_CLAIMS, '1') ?? '1'));

        return $raw !== '0' && strtolower($raw) !== 'false' && strtolower($raw) !== 'off';
    }
}