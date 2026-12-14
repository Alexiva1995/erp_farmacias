<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductLotStatusLog extends Model
{
    public $timestamps = false;

    /**
     * Tabla asociada al historial de cambios de estado sanitario de lotes.
     *
     * @var string
     */
    protected $table = 'product_lot_status_logs';

    /**
     * Atributos asignables masivamente.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'product_lot_id',
        'user_id',
        'old_status',
        'new_status',
        'reason',
        'quantity_snapshot',
        'created_at',
    ];

    /**
     * Conversiones nativas de atributos.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'quantity_snapshot' => 'float',
        'created_at' => 'datetime',
    ];

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
