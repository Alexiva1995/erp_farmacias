<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla de staging para estandarización de nombres del catálogo maestro.
     */
    public function up(): void
    {
        if (Schema::hasTable('product_name_standardizations')) {
            return;
        }

        Schema::create('product_name_standardizations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->unique();
            $table->string('barcode', 100)->nullable()->index();
            $table->string('original_name', 500);
            $table->string('proposed_name', 500)->nullable();
            $table->string('original_active_ingredient', 500)->nullable();
            $table->string('proposed_active_ingredient', 500)->nullable();
            $table->unsignedBigInteger('original_laboratory_id')->nullable();
            $table->string('extracted_laboratory', 255)->nullable();
            $table->unsignedBigInteger('resolved_laboratory_id')->nullable();
            $table->string('proposed_laboratory_name', 255)->nullable()->index();
            $table->string('lab_action', 40)->default('none')->index();
            $table->string('confidence', 20)->default('low')->index();
            $table->json('validation_flags')->nullable();
            $table->string('status', 30)->default('pending')->index();
            $table->string('batch_id', 64)->nullable()->index();
            $table->text('notes')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Revertir la creación de la tabla de staging.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_name_standardizations');
    }
};
