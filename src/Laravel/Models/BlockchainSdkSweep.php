<?php

namespace BlockchainSdk\Laravel\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BlockchainSdkSweep extends Model
{
    protected $table = 'blockchainsdk_sweeps';

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:8',
        'fee_spent' => 'decimal:8',
        'is_credited' => 'boolean',
        'credited_at' => 'datetime',
    ];

    public function getCasts(): array
    {
        $casts = parent::getCasts();
        if (($this->attributes['network'] ?? null) === 'solana') {
            $casts['fee_spent'] = 'decimal:9';
            if (empty($this->attributes['token_contract'])) {
                $casts['amount'] = 'decimal:9';
            }
        }

        return $casts;
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(BlockchainSdkWallet::class, 'wallet_id');
    }

    public function markAsCredited(): bool
    {
        return $this->update([
            'is_credited' => true,
            'credited_at' => now(),
        ]);
    }
}
