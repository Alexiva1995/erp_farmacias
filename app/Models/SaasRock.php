<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasRockStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasRock extends Model
{
    use CentralConnection, SoftDeletes;

    protected $table = 'saas_rocks';

    protected $fillable = [
        'title',
        'description',
        'quarter',
        'owner_name',
        'owner_user_id',
        'due_date',
        'status',
        'progress_pct',
        'notes',
    ];

    protected $casts = [
        'owner_user_id' => 'integer',
        'due_date' => 'date:Y-m-d',
        'status' => SaasRockStatusEnum::class,
        'progress_pct' => 'integer',
    ];

    /**
     * Usuario responsable vinculado en la base central (opcional).
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
