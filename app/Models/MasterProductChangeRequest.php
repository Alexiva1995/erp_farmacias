<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MasterChangeRequestStatusEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MasterProductChangeRequest extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'master_product_change_requests';

    protected $fillable = [
        'tenant_id',
        'master_product_id',
        'tenant_product_id',
        'barcode',
        'previous_values',
        'proposed_changes',
        'reason',
        'status',
        'requested_by_user_id',
        'requested_by_name',
        'reviewed_by_user_id',
        'reviewed_by_name',
        'review_notes',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_values' => 'array',
            'proposed_changes' => 'array',
            'status' => MasterChangeRequestStatusEnum::class,
            'reviewed_at' => 'datetime',
        ];
    }
}
