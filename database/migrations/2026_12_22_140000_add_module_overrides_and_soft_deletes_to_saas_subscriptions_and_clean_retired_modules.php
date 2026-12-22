<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar module_overrides y SoftDeletes a saas_subscriptions y limpiar módulos retirados en saas_plans.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_subscriptions')) {
            Schema::table('saas_subscriptions', function (Blueprint $table) {
                if (!Schema::hasColumn('saas_subscriptions', 'module_overrides')) {
                    $table->json('module_overrides')->nullable();
                }

                if (!Schema::hasColumn('saas_subscriptions', 'deleted_at')) {
                    $table->softDeletes();
                }
            });
        }

        // Limpiar el módulo retirado 'wholesale' de los planes existentes (compatible MySQL y SQLite)
        if (Schema::hasTable('saas_plans')) {
            $plans = DB::table('saas_plans')
                ->select(['id', 'included_modules'])
                ->whereNotNull('included_modules')
                ->get();

            foreach ($plans as $plan) {
                $modules = is_string($plan->included_modules)
                    ? json_decode($plan->included_modules, true)
                    : $plan->included_modules;

                if (!is_array($modules)) {
                    continue;
                }

                $filtered = array_values(array_filter(
                    $modules,
                    static fn (mixed $module): bool => is_string($module) && strtolower(trim($module)) !== 'wholesale'
                ));

                if (count($filtered) !== count($modules)) {
                    DB::table('saas_plans')
                        ->where('id', $plan->id)
                        ->update([
                            'included_modules' => json_encode($filtered),
                            'updated_at' => now(),
                        ]);
                }
            }
        }
    }

    /**
     * Revertir module_overrides y SoftDeletes en saas_subscriptions.
     */
    public function down(): void
    {
        if (Schema::hasTable('saas_subscriptions')) {
            Schema::table('saas_subscriptions', function (Blueprint $table) {
                if (Schema::hasColumn('saas_subscriptions', 'module_overrides')) {
                    $table->dropColumn('module_overrides');
                }

                if (Schema::hasColumn('saas_subscriptions', 'deleted_at')) {
                    $table->dropSoftDeletes();
                }
            });
        }
    }
};
