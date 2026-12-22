<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla central saas_settings para parámetros comerciales y de cobro SaaS.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_settings')) {
            Schema::create('saas_settings', function (Blueprint $table) {
                $table->id();
                $table->boolean('enforce_suspensions')->default(false);
                $table->unsignedSmallInteger('default_grace_days')->default(5);
                $table->unsignedSmallInteger('past_due_days_before_suspension')->default(7);
                $table->decimal('default_cop_rate', 14, 4)->default(3400.0000);
                $table->string('admin_notify_email', 190)->nullable();
                $table->string('binance_email', 190)->nullable();
                $table->string('bs_banco', 150)->nullable();
                $table->string('bs_cuenta', 100)->nullable();
                $table->string('bs_titular', 150)->nullable();
                $table->string('bs_cedula', 50)->nullable();
                $table->string('cop_cuenta', 100)->nullable();
                $table->string('cop_titular', 150)->nullable();
                $table->string('cop_cc', 50)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Eliminar tabla central saas_settings.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_settings');
    }
};
