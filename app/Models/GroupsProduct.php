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
                if (!config("database.connections.{$masterConn}") || !\Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('groups_products')) {
                    return;
                }

                $name = mb_substr(trim((string) $group->name), 0, 255);
                if ($name === '') {
                    return;
                }

                $existingById = \Illuminate\Support\Facades\DB::connection($masterConn)
                    ->table('groups_products')
                    ->where('id', (int) $group->id)
                    ->first(['id', 'name']);

                if ($existingById) {
                    $existingName = mb_strtolower(trim((string) $existingById->name));
                    if ($existingName !== mb_strtolower($name)) {
                        \Illuminate\Support\Facades\Log::warning("GroupsProduct::saved omitió sobrescribir master_catalog.groups_products#{$group->id}: colisión de ID ('{$name}' vs '{$existingById->name}').");
                    }
                    return;
                }

                $existsByName = \Illuminate\Support\Facades\DB::connection($masterConn)
                    ->table('groups_products')
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                    ->exists();

                if ($existsByName) {
                    return;
                }

                \Illuminate\Support\Facades\DB::connection($masterConn)
                    ->table('groups_products')
                    ->insert([
                        'name' => $name,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Error sincronizando GroupsProduct #{$group->id} hacia master_catalog: " . $e->getMessage());
            }
        });
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'group_id');
    }
}
