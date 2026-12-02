<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupplierStructureRequestStatus;
use Illuminate\Database\Eloquent\Model;

class SupplierStructureRequest extends Model
{
    protected $fillable = [
        'master_supplier_id',
        'supplier_name',
        'supplier_rif',
        'tenant_id',
        'tenant_name',
        'connection_type',
        'format_type',
        'current_structure',
        'proposed_structure',
        'requested_by_user_id',
        'requested_by_name',
        'status',
        'reviewed_by_name',
        'review_notes',
        'reviewed_at',
    ];

    protected $casts = [
        'master_supplier_id' => 'integer',
        'requested_by_user_id' => 'integer',
        'current_structure' => 'array',
        'proposed_structure' => 'array',
        'status' => SupplierStructureRequestStatus::class,
        'reviewed_at' => 'datetime',
    ];
}
