<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductMarketSnapshot extends Model
{
    protected $fillable = [
        'barcode',
        'week_key',
        'min_usd',
        'avg_usd',
        'total_supplier_stock',
        'suppliers_count',
    ];

    protected $casts = [
        'min_usd'              => 'float',
        'avg_usd'              => 'float',
        'total_supplier_stock' => 'integer',
        'suppliers_count'      => 'integer',
    ];
}
