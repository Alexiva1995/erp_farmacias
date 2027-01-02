<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea las tablas centrales de Growth & Control Comercial y extiende saas_leads
     * con columnas de protección comercial y embudo de conversión (sin duplicar tablas).
     */
    public function up(): void
    {
        // Extender saas_leads con campos de embudo Growth y protección comercial de 60 días
        if (Schema::hasTable('saas_leads')) {
            Schema::table('saas_leads', function (Blueprint $table) {
                if (!Schema::hasColumn('saas_leads', 'vertical')) {
                    $table->string('vertical', 40)->default('pharmacy')->after('pharmacy_name');
                }
                if (!Schema::hasColumn('saas_leads', 'demo_done_at')) {
                    $table->dateTime('demo_done_at')->nullable()->after('demo_scheduled_at');
                }
                if (!Schema::hasColumn('saas_leads', 'trial_started_at')) {
                    $table->date('trial_started_at')->nullable()->after('demo_done_at');
                }
                if (!Schema::hasColumn('saas_leads', 'first_paid_at')) {
                    $table->date('first_paid_at')->nullable()->after('trial_started_at');
                }
                if (!Schema::hasColumn('saas_leads', 'protected_until')) {
                    $table->date('protected_until')->nullable()->index()->after('first_paid_at');
                }
                if (!Schema::hasColumn('saas_leads', 'lost_reason')) {
                    $table->text('lost_reason')->nullable()->after('notes');
                }
            });
        }

        // Rocas trimestrales EOS (90 días)
        if (!Schema::hasTable('saas_rocks')) {
            Schema::create('saas_rocks', function (Blueprint $table) {
                $table->id();
                $table->string('title', 200);
                $table->text('description')->nullable();
                $table->string('quarter', 12)->index(); // Ej: 2026-Q4
                $table->string('owner_name', 120);
                $table->unsignedBigInteger('owner_user_id')->nullable()->index();
                $table->date('due_date')->index();
                $table->string('status', 20)->default('on_track')->index(); // on_track | off_track | done
                $table->unsignedTinyInteger('progress_pct')->default(0);
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        // Metas y umbrales configurables de semáforo para el Scorecard Semanal EOS
        if (!Schema::hasTable('saas_scorecard_targets')) {
            Schema::create('saas_scorecard_targets', function (Blueprint $table) {
                $table->id();
                $table->string('metric_key', 64)->unique();
                $table->string('label', 120);
                $table->string('unit', 20)->default('count'); // count | pct | usd
                $table->decimal('target_value', 12, 2)->default(0);
                $table->decimal('warning_value', 12, 2)->default(0);
                $table->string('direction', 24)->default('higher_is_better'); // higher_is_better | lower_is_better
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
            });

            $now = now();
            DB::table('saas_scorecard_targets')->insertOrIgnore([
                [
                    'metric_key' => 'validated_route_visits',
                    'label' => 'Visitas en ruta validadas / semana',
                    'unit' => 'count',
                    'target_value' => 20,
                    'warning_value' => 12,
                    'direction' => 'higher_is_better',
                    'sort_order' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'metric_key' => 'qualified_conversations',
                    'label' => 'Conversaciones calificadas (Ads + WA)',
                    'unit' => 'count',
                    'target_value' => 25,
                    'warning_value' => 15,
                    'direction' => 'higher_is_better',
                    'sort_order' => 2,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'metric_key' => 'demos_scheduled',
                    'label' => 'Demos agendadas',
                    'unit' => 'count',
                    'target_value' => 8,
                    'warning_value' => 4,
                    'direction' => 'higher_is_better',
                    'sort_order' => 3,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'metric_key' => 'demos_done',
                    'label' => 'Demos realizadas',
                    'unit' => 'count',
                    'target_value' => 6,
                    'warning_value' => 3,
                    'direction' => 'higher_is_better',
                    'sort_order' => 4,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'metric_key' => 'demo_close_rate_pct',
                    'label' => 'Tasa de cierre en demo (%)',
                    'unit' => 'pct',
                    'target_value' => 30,
                    'warning_value' => 15,
                    'direction' => 'higher_is_better',
                    'sort_order' => 5,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'metric_key' => 'new_trials',
                    'label' => 'Nuevas pruebas gratis (30d)',
                    'unit' => 'count',
                    'target_value' => 5,
                    'warning_value' => 2,
                    'direction' => 'higher_is_better',
                    'sort_order' => 6,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'metric_key' => 'new_paid_clients',
                    'label' => 'Nuevos pagos efectivos ($30)',
                    'unit' => 'count',
                    'target_value' => 3,
                    'warning_value' => 1,
                    'direction' => 'higher_is_better',
                    'sort_order' => 7,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'metric_key' => 'churn_rate_pct',
                    'label' => 'Bajas / Churn (%)',
                    'unit' => 'pct',
                    'target_value' => 5,
                    'warning_value' => 10,
                    'direction' => 'lower_is_better',
                    'sort_order' => 8,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'metric_key' => 'collection_on_time_pct',
                    'label' => 'Cobranza al día (%)',
                    'unit' => 'pct',
                    'target_value' => 90,
                    'warning_value' => 75,
                    'direction' => 'higher_is_better',
                    'sort_order' => 9,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        // Cierres mensuales congelados para Rolling Forecast real (Bottom-Up)
        if (!Schema::hasTable('saas_monthly_snapshots')) {
            Schema::create('saas_monthly_snapshots', function (Blueprint $table) {
                $table->id();
                $table->string('period', 7)->unique(); // YYYY-MM
                $table->unsignedInteger('active_start')->default(0);
                $table->unsignedInteger('new_from_ads')->default(0);
                $table->unsignedInteger('new_from_reps')->default(0);
                $table->unsignedInteger('new_organic')->default(0);
                $table->unsignedInteger('churned')->default(0);
                $table->unsignedInteger('active_end')->default(0);
                $table->decimal('mrr_real_usd', 12, 2)->default(0);
                $table->decimal('collected_real_usd', 12, 2)->default(0);
                $table->decimal('meta_ads_spend_usd', 12, 2)->default(0);
                $table->decimal('reps_cost_usd', 12, 2)->default(0);
                $table->decimal('fixed_costs_usd', 12, 2)->default(0);
                $table->decimal('net_cashflow_usd', 12, 2)->default(0);
                $table->unsignedInteger('leads_ads_count')->default(0);
                $table->decimal('cpl_real_usd', 12, 2)->default(0);
                $table->decimal('cac_real_usd', 12, 2)->default(0);
                $table->decimal('churn_rate_pct', 6, 2)->default(0);
                $table->boolean('is_closed')->default(false);
                $table->dateTime('closed_at')->nullable();
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Revierte las tablas de Growth & Control Comercial y las columnas añadidas a saas_leads.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_monthly_snapshots');
        Schema::dropIfExists('saas_scorecard_targets');
        Schema::dropIfExists('saas_rocks');

        if (Schema::hasTable('saas_leads')) {
            Schema::table('saas_leads', function (Blueprint $table) {
                $columns = ['vertical', 'demo_done_at', 'trial_started_at', 'first_paid_at', 'protected_until', 'lost_reason'];
                foreach ($columns as $column) {
                    if (Schema::hasColumn('saas_leads', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
