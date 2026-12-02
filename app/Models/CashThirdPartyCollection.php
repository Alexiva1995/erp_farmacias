<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashThirdPartyCollection extends Model
{
    protected $table = 'cash_third_party_collections';

    protected $fillable = [
        'cash_closing_id',
        'user_id',
        'provider',
        'reference',
        'currency',
        'payment_method',
        'amount',
        'notes',
        'collected_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'collected_at' => 'datetime',
    ];

    /**
     * Caja de turno a la que pertenece el recaudo.
     */
    public function cashClosing(): BelongsTo
    {
        return $this->belongsTo(CashClosing::class, 'cash_closing_id');
    }

    /**
     * Usuario/vendedor que registró el ingreso en gaveta.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
