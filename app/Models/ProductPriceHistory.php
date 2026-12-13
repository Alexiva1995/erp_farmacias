<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductPriceHistory extends Model
{
    use HasFactory;

    protected $table = 'product_price_histories';

    protected $fillable = [
        'product_id',
        'user_id',
        'supplier_id',
        'old_unit_cost',
        'new_unit_cost',
        'old_sale_price',
        'new_sale_price',
        'source',
        'reference',
        'notes',
    ];

    protected $casts = [
        'old_unit_cost' => 'float',
        'new_unit_cost' => 'float',
        'old_sale_price' => 'float',
        'new_sale_price' => 'float',
    ];

    /**
     * Producto al que pertenece el cambio de precio/costo.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Usuario que ejecutó la modificación.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Proveedor asociado a la compra que originó el cambio de costo.
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
