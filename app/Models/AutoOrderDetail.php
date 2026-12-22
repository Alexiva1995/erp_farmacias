<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class AutoOrderDetail extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ["order_id", "product_id", "product_suppliers_id", "best_supplier_id", "best_unit_cost_usd", "quantity", "unit_cost", "subtotal", 'received', 'status', 'supplier_confirmed', 'supplier_rejected_reason'];

    public function order()
    {
        return $this->belongsTo(AutoOrder::class, "order_id");
    }

    public function autoOrder()
    {
        return $this->belongsTo(AutoOrder::class, "order_id");
    }

    public function productSupplier()
    {
        return $this->belongsTo(ProductSupplier::class, "product_suppliers_id")->withTrashed();
    }

    public function product()
    {
        return $this->belongsTo(Product::class, "product_id");
    }
}
