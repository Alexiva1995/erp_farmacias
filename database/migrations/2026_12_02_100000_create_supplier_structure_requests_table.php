<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('supplier_structure_requests')) {
            return;
        }

        Schema::create('supplier_structure_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_supplier_id')->nullable()->index();
            $table->string('supplier_name');
            $table->string('supplier_rif', 50)->nullable()->index();
            $table->string('tenant_id', 100)->index();
            $table->string('tenant_name', 150)->nullable();
            $table->string('connection_type', 30)->default('file');
            $table->string('format_type', 20)->default('primary');
            $table->json('current_structure')->nullable();
            $table->json('proposed_structure');
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->string('requested_by_name', 150)->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->string('reviewed_by_name', 150)->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_structure_requests');
    }
};
