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

        return __('Send the exact order total to the MoMo number below only. Use your username as the reference. Upload a clear screenshot of the successful payment before submitting.');
    }
}