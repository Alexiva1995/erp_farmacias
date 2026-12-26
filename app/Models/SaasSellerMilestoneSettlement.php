<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSellerMilestoneSettlement extends Model
{
    use CentralConnection;

    protected $table = 'saas_seller_milestone_settlements';

    protected $fillable = [
        'seller_id',
        'milestone_number',
        'period',
        'active_clients_count',
        'bonus_usd',
        'settled_by',
        'settled_at',
    ];

    protected $casts = [
        'seller_id' => 'integer',
        'milestone_number' => 'integer',
        'active_clients_count' => 'integer',
        'bonus_usd' => 'float',
        'settled_by' => 'integer',
        'settled_at' => 'datetime',
    ];

    /**
     * Vendedor comercial al que corresponde el hito liquidado.
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }
}
