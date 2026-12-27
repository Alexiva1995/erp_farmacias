<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Alinear el catálogo preconfigurado de planes SaaS con los planes activos actuales (Esencial y Pro)
     * y retirar el plan legacy enterprise si no tiene suscripciones asociadas.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_plans')) {
            return;
        }

        $now = now();

        $defaults = [
            'basic' => [
                'name' => 'Esencial',
                'description' => 'Licencia esencial para una sede con punto de venta, control de inventario y facturación.',
                'billing_cycle' => 'monthly',
                'price_usd' => 30.00,
                'setup_fee_usd' => 0.00,
                'trial_days' => 14,
                'grace_days' => 5,
                'max_users' => 5,
                'max_branches' => 1,
                'included_modules' => json_encode(['tpv', 'inventory', 'crm', 'finances']),
                'features' => json_encode([
                    '1 Sede activa',
                    'Punto de venta y control de inventario',
                    'Facturación y reportes operativos',
                    'Soporte estándar incluido',
                ]),
                'is_active' => true,
            ],
            'pro' => [
                'name' => 'Pro',
                'description' => 'Licencia avanzada con inteligencia de negocios (BI), asistente IA, multisede y automatizaciones.',
                'billing_cycle' => 'monthly',
                'price_usd' => 50.00,
                'setup_fee_usd' => 0.00,
                'trial_days' => 14,
                'grace_days' => 7,
                'max_users' => 20,
                'max_branches' => 5,
                'included_modules' => json_encode(['tpv', 'inventory', 'crm', 'finances', 'bi', 'rrhh', 'ia_assistant', 'telegram']),
                'features' => json_encode([
                    'Hasta 5 sedes / sucursales',
                    'Módulos BI, RRHH y Asistente IA',
                    'Alertas en tiempo real por Telegram',
                    'Soporte prioritario incluido',
                ]),
                'is_active' => true,
            ],
        ];

        foreach ($defaults as $code => $attributes) {
            $exists = DB::table('saas_plans')->where('code', $code)->exists();
            if ($exists) {
                DB::table('saas_plans')
                    ->where('code', $code)
                    ->update(array_merge($attributes, ['updated_at' => $now]));
            } else {
                DB::table('saas_plans')->insert(array_merge(
                    ['code' => $code],
                    $attributes,
                    ['created_at' => $now, 'updated_at' => $now]
                ));
            }
        }

        $enterprisePlan = DB::table('saas_plans')->where('code', 'enterprise')->first();
        if ($enterprisePlan) {
            $hasSubscriptions = Schema::hasTable('saas_subscriptions')
                && DB::table('saas_subscriptions')
                    ->where(function ($query) use ($enterprisePlan): void {
                        $query->where('saas_plan_id', $enterprisePlan->id)
                            ->orWhereRaw('LOWER(plan_code) = ?', ['enterprise']);
                    })
                    ->exists();

            if ($hasSubscriptions) {
                DB::table('saas_plans')
                    ->where('id', $enterprisePlan->id)
                    ->update(['is_active' => false, 'updated_at' => $now]);
            } else {
                DB::table('saas_plans')->where('id', $enterprisePlan->id)->delete();
            }
        }
    }

    /**
     * Revertir la desactivación del plan legacy si aplica.
     */
    public function down(): void
    {
        if (!Schema::hasTable('saas_plans')) {
            return;
        }

        if (DB::table('saas_plans')->where('code', 'enterprise')->exists()) {
            DB::table('saas_plans')
                ->where('code', 'enterprise')
                ->update(['is_active' => true, 'updated_at' => now()]);
        }
    }
};
