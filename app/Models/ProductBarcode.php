<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductBarcode extends Model
{
    use HasFactory;

    protected $table = 'product_barcodes';

    protected $fillable = [
        'product_id',
        'barcode',
        'label',
    ];

    /**
     * Producto propietario del código de barras alterno.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
