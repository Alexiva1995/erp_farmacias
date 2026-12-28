<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla central saas_leads para controlar potenciales clientes (prospectos)
     * del panel Control SaaS / Master.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_leads')) {
            return;
        }

        Schema::create('saas_leads', function (Blueprint $table) {
            $table->id();
            $table->string('pharmacy_name', 180)->nullable()->index();
            $table->string('owner_name', 180)->nullable()->index();
            $table->string('phone', 40)->nullable()->index();
            $table->string('phone_normalized', 30)->nullable()->index();
            $table->string('channel', 30)->default('whatsapp')->index();
            $table->string('status', 30)->default('contacted')->index();
            $table->date('next_follow_up_at')->nullable()->index();
            $table->unsignedBigInteger('seller_id')->nullable()->index();
            $table->string('converted_tenant_id', 64)->nullable()->index();
            $table->text('notes')->nullable();
            $table->string('source', 60)->default('manual');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'next_follow_up_at'], 'saas_leads_status_followup_idx');
        });
    }

    /**
     * Revertir la migración eliminando la tabla saas_leads.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_leads');
    }
};
