<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('supplier_connections')) {
            return;
        }

        if (!Schema::hasColumn('supplier_connections', 'client_code')) {
            Schema::table('supplier_connections', function (Blueprint $table) {
                $table->string('client_code', 50)->nullable()->after('username');
            });
        }

        // Extraer código de cliente desde invoice_path (ej. Facturas/6345 -> 6345) en conexiones existentes
        $connections = DB::table('supplier_connections')
            ->whereNull('client_code')
            ->whereNotNull('invoice_path')
            ->get(['id', 'invoice_path']);

        foreach ($connections as $conn) {
            $trimmed = trim((string) str_replace('\\', '/', $conn->invoice_path), '/');
            if ($trimmed === '') {
                continue;
            }
            $parts = explode('/', $trimmed);
            $last = trim((string) end($parts));
            if ($last !== '' && preg_match('/^\d{1,6}$/', $last)) {
                DB::table('supplier_connections')
                    ->where('id', $conn->id)
                    ->update(['client_code' => $last]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('supplier_connections') && Schema::hasColumn('supplier_connections', 'client_code')) {
            Schema::table('supplier_connections', function (Blueprint $table) {
                $table->dropColumn('client_code');
            });
        }
    }
};
