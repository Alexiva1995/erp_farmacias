<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceDetail extends Model
{
    protected $fillable = [
        'invoice_id',
        'product_id',
        'product_variant_id',
        'supplier_discount_percentage',
        'auto_order_id',
        'lot_number',
        'expiration_date',
        'quantity',
        'unit_cost',
        'total_cost',
        'location',
        'tax_enabled',
        'auto_order_details_id',
        'display_order'
    ];

    public const FILLABLEDETAILS = [
        'quantity',
        'unit_cost',
        'lot_number',
        'expiration_date',
        'total_cost',
        'product_id',
        'product_variant_id',
        'tax_enabled',
    ];

    protected $fillableDetails = self::FILLABLEDETAILS;

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes()->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function autoOrderDetail(): BelongsTo
    {
        return $this->belongsTo(AutoOrderDetail::class);
    }
}
