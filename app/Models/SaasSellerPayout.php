<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSellerPayout extends Model
{
    use CentralConnection;

    protected $table = 'saas_seller_payouts';

    protected $fillable = [
        'seller_id',
        'period_from',
        'period_to',
        'first_month_usd',
        'recurring_usd',
        'bonuses_usd',
        'total_usd',
        'payment_method',
        'reference_number',
        'paid_at',
        'expense_id',
        'transaction_id',
        'notes',
        'paid_by',
    ];

    protected $casts = [
        'seller_id' => 'integer',
        'period_from' => 'date',
        'period_to' => 'date',
        'first_month_usd' => 'float',
        'recurring_usd' => 'float',
        'bonuses_usd' => 'float',
        'total_usd' => 'float',
        'paid_at' => 'datetime',
        'expense_id' => 'integer',
        'transaction_id' => 'integer',
        'paid_by' => 'integer',
    ];

    /**
     * Vendedor que recibe la liquidación.
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }

    /**
     * Gasto generado automáticamente en expenses.
     */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }

    /**
     * Egreso generado automáticamente en transactions.
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transaction_id');
    }

    /**
     * Comisiones individuales cubiertas por esta liquidación.
     */
    public function commissions(): HasMany
    {
        return $this->hasMany(SaasSellerCommission::class, 'payout_id');
    }
}
