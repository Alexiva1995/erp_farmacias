<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla master_laboratory_duplicate_rejections en la conexión master_catalog.
     */
    public function up(): void
    {
        if (!config('database.connections.master_catalog')) {
            return;
        }

        try {
            $schema = Schema::connection('master_catalog');
        } catch (\Throwable) {
            return;
        }

        if ($schema->hasTable('master_laboratory_duplicate_rejections')) {
            return;
        }

        $schema->create('master_laboratory_duplicate_rejections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('laboratory_a_id');
            $table->unsignedBigInteger('laboratory_b_id')->index('mldr_lab_b_idx');
            $table->string('source', 32)->default('fuzzy');
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->unique(
                ['laboratory_a_id', 'laboratory_b_id'],
                'mldr_pair_unique'
            );
        });
    }

    /**
     * Elimina la tabla master_laboratory_duplicate_rejections de master_catalog.
     */
    public function down(): void
    {
        if (!config('database.connections.master_catalog')) {
            return;
        }

        try {
            Schema::connection('master_catalog')->dropIfExists('master_laboratory_duplicate_rejections');
        } catch (\Throwable) {
        }
    }
};
