<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar campos de brief para demo y registro de objeciones a saas_leads.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_leads')) {
            return;
        }

        Schema::table('saas_leads', function (Blueprint $table) {
            if (!Schema::hasColumn('saas_leads', 'current_system')) {
                $table->string('current_system', 120)->nullable()->after('notes');
            }
            if (!Schema::hasColumn('saas_leads', 'main_pain_point')) {
                $table->string('main_pain_point', 180)->nullable()->after('current_system');
            }
            if (!Schema::hasColumn('saas_leads', 'main_objection')) {
                $table->string('main_objection', 180)->nullable()->after('main_pain_point');
            }
            if (!Schema::hasColumn('saas_leads', 'demo_scheduled_at')) {
                $table->dateTime('demo_scheduled_at')->nullable()->after('next_follow_up_at')->index();
            }
        });
    }

    /**
     * Revertir la migración eliminando los campos de brief para demo.
     */
    public function down(): void
    {
        if (!Schema::hasTable('saas_leads')) {
            return;
        }

        Schema::table('saas_leads', function (Blueprint $table) {
            $columns = array_filter([
                Schema::hasColumn('saas_leads', 'current_system') ? 'current_system' : null,
                Schema::hasColumn('saas_leads', 'main_pain_point') ? 'main_pain_point' : null,
                Schema::hasColumn('saas_leads', 'main_objection') ? 'main_objection' : null,
                Schema::hasColumn('saas_leads', 'demo_scheduled_at') ? 'demo_scheduled_at' : null,
            ]);

            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
