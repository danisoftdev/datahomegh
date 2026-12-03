<?php

namespace App\Support;

use App\Models\User;

final class AgentMomoNumber
{
    /**
     * MoMo number buyers should pay when linked to this agent (set by admin on the agent profile).
     */
    public static function forAgent(?User $agent): ?string
    {
        if ($agent === null) {
            return null;
        }

        $momo = trim((string) ($agent->momo_number ?? ''));
        if ($momo !== '') {
            return $momo;
        }

        $wa = trim((string) ($agent->whatsapp_number ?? ''));
        if ($wa !== '') {
            return $wa;
        }

        $phone = trim((string) ($agent->phone ?? ''));

        return $phone !== '' ? $phone : null;
    }
}