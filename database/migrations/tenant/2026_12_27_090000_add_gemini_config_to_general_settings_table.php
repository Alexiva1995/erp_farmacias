<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('general_settings')) {
            return;
        }

        Schema::table('general_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('general_settings', 'gemini_enabled')) {
                $table->boolean('gemini_enabled')->default(true);
            }
            if (!Schema::hasColumn('general_settings', 'gemini_api_key')) {
                $table->text('gemini_api_key')->nullable();
            }
            if (!Schema::hasColumn('general_settings', 'gemini_backup_api_key')) {
                $table->text('gemini_backup_api_key')->nullable();
            }
            if (!Schema::hasColumn('general_settings', 'gemini_strategy')) {
                $table->string('gemini_strategy', 30)->default('cost_first');
            }
            if (!Schema::hasColumn('general_settings', 'gemini_model_priority')) {
                $table->json('gemini_model_priority')->nullable();
            }
            if (!Schema::hasColumn('general_settings', 'gemini_disabled_models')) {
                $table->json('gemini_disabled_models')->nullable();
            }
            if (!Schema::hasColumn('general_settings', 'gemini_last_tested_at')) {
                $table->timestamp('gemini_last_tested_at')->nullable();
            }
            if (!Schema::hasColumn('general_settings', 'gemini_last_status')) {
                $table->string('gemini_last_status', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('general_settings')) {
            return;
        }

        $columns = [
            'gemini_enabled',
            'gemini_api_key',
            'gemini_backup_api_key',
            'gemini_strategy',
            'gemini_model_priority',
            'gemini_disabled_models',
            'gemini_last_tested_at',
            'gemini_last_status',
        ];

        $existing = array_values(array_filter(
            $columns,
            static fn (string $col): bool => Schema::hasColumn('general_settings', $col)
        ));

        if (!empty($existing)) {
            Schema::table('general_settings', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }
};
