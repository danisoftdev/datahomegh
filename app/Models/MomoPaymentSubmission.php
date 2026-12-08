<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MomoPaymentSubmission extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const PURPOSE_AGENT_SHOP_ORDER = 'agent_shop_order';

    public const PURPOSE_AGENT_REGISTRATION = 'agent_registration';

    public const PURPOSE_WALLET_TOPUP = 'wallet_topup';

    protected $fillable = [
        'user_id',
        'purpose',
        'amount',
        'momo_transaction_id',
        'receipt_path',
        'status',
        'metadata',
        'reviewed_by_user_id',
        'reviewed_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'metadata' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'momo_payment_submission_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}