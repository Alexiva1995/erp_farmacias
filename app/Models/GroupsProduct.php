<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class GroupsProduct extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'name',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */


    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected static function booted(): void
    {
        static::saved(function (GroupsProduct $group): void {
            if (!function_exists('tenancy') || !tenancy()->initialized) {
                return;
            }
            try {
                $masterConn = 'master_catalog';
                if (!\Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('groups_products')) {
                    return;
                }
                \Illuminate\Support\Facades\DB::connection($masterConn)
                    ->table('groups_products')
                    ->updateOrInsert(
                        ['id' => (int) $group->id],
                        [
                            'name' => mb_substr(trim((string) $group->name), 0, 255),
                            'updated_at' => now(),
                            'created_at' => now(),
                        ]
                    );
            } catch (\Throwable) {
                // No interrumpir operación del tenant si el Master no está accesible
            }
        });
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'group_id');
    }
}
