<?php

namespace App\Support;

use App\Models\User;

final class AgentShopBuyerPolicy
{
    public static function walletCutoffGhs(): string
    {
        return bcadd((string) config('datahome.agent_shop.wallet_cutoff_ghs', 5), '0', 2);
    }

    public static function isAgentShopBuyer(User $buyer): bool
    {
        return $buyer->isBuyer() && $buyer->agent_id !== null;
    }

    public static function requiresPaystackCheckout(User $buyer): bool
    {
        if (! self::isAgentShopBuyer($buyer)) {
            return false;
        }

        return (bool) $buyer->paystack_checkout_only;
    }

    public static function canUseWalletCheckout(User $buyer): bool
    {
        if (! self::isAgentShopBuyer($buyer)) {
            return true;
        }

        if ($buyer->paystack_checkout_only) {
            return false;
        }

        $buyer->loadMissing('wallet');
        $balance = bcadd((string) ($buyer->wallet?->balance ?? '0'), '0', 2);

        return bccomp($balance, self::walletCutoffGhs(), 2) > 0;
    }

    public static function applyWalletCutoffIfNeeded(User $buyer): void
    {
        if (! self::isAgentShopBuyer($buyer) || $buyer->paystack_checkout_only) {
            return;
        }

        $buyer->loadMissing('wallet');
        $balance = bcadd((string) ($buyer->wallet?->balance ?? '0'), '0', 2);

        if (bccomp($balance, self::walletCutoffGhs(), 2) <= 0) {
            $buyer->paystack_checkout_only = true;
            $buyer->save();
        }
    }

    public static function canReceiveAgentWalletCredit(User $buyer): bool
    {
        return self::isAgentShopBuyer($buyer) && ! $buyer->paystack_checkout_only;
    }

    /**
     * Agent-shop buyer must use Paystack or manual MoMo (not wallet).
     */
    public static function requiresExternalCheckout(User $buyer): bool
    {
        if (! self::isAgentShopBuyer($buyer)) {
            return false;
        }

        if (self::requiresPaystackCheckout($buyer)) {
            return true;
        }

        return ! self::canUseWalletCheckout($buyer);
    }

    public static function externalCheckoutRequiredMessage(): string
    {
        return self::externalPaymentHint(
            __('Your account must pay with Paystack or Mobile Money for each order.'),
            __('Your account must pay with Paystack for each order.'),
            __('Your account must pay with Mobile Money for each order.'),
        );
    }

    public static function walletTooLowForCheckoutMessage(): string
    {
        return self::externalPaymentHint(
            __('Your wallet balance is too low. Pay with Paystack or Mobile Money for your next order.'),
            __('Your wallet balance is too low. Pay with Paystack for your next order.'),
            __('Your wallet balance is too low. Pay with Mobile Money for your next order.'),
        );
    }

    private static function externalPaymentHint(string $both, string $paystackOnly, string $momoOnly): string
    {
        $paystack = PaystackPlatformPolicy::isEnabled();
        $momo = PaystackPlatformPolicy::momoPaymentsEnabled();

        if ($paystack && $momo) {
            return $both;
        }

        if ($paystack) {
            return $paystackOnly;
        }

        if ($momo) {
            return $momoOnly;
        }

        return __('Online payment is turned off. Contact support.');
    }
}
