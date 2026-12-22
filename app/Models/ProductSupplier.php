<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductSupplier extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        "product_id",
        "supplier_id",
        "catalog_format",
        "barcode_match",
        "name",
        "laboratory",
        "expiration",
        "lot_number",
        "credit_days",
        "unit_cost",
        "unit_cost_usd",
        "connection_date",
        "cod_supplier",
        "quantity",
        "unit_cost_with_discount",
        "unit_cost_usd_with_discount",
        "active_ingredient",
        "discount_percentage",
        "is_ai_matched",
        "is_active",
    ];

    protected $casts = [
        "credit_days" => "integer",
        "discount_percentage" => "float",
        "is_ai_matched" => "boolean",
        "is_active" => "boolean",
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function autoOrderDetails()
    {
        return $this->hasMany(AutoOrderDetail::class, "product_suppliers_id");
    }
}
