<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega la columna document_number (cédula) a la tabla central saas_sellers.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_sellers') && !Schema::hasColumn('saas_sellers', 'document_number')) {
            Schema::table('saas_sellers', function (Blueprint $table): void {
                $table->string('document_number', 30)->nullable()->after('name');
            });
        }
    }

    /**
     * Revierte la columna document_number en saas_sellers.
     */
    public function down(): void
    {
        if (Schema::hasTable('saas_sellers') && Schema::hasColumn('saas_sellers', 'document_number')) {
            Schema::table('saas_sellers', function (Blueprint $table): void {
                $table->dropColumn('document_number');
            });
        }
    }
};
