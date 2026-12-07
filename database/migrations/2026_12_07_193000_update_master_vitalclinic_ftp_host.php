<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $updateTable = static function (?string $connectionName = null): void {
            $schema = $connectionName ? Schema::connection($connectionName) : Schema::getFacadeRoot();
            $db = $connectionName ? DB::connection($connectionName) : DB::getFacadeRoot();

            if (!$schema->hasTable('supplier_connections')) {
                return;
            }

            $db->table('supplier_connections')
                ->where('type', 'ftp')
                ->whereIn('host', ['ftp1.vitalclinicdrogueria.com', '195.35.33.28'])
                ->update([
                    'host' => 'ftp3.vitalclinicdrogueria.com',
                    'updated_at' => now(),
                ]);

            $db->table('supplier_connections')
                ->where('type', 'ftp')
                ->where('host', 'LIKE', '%vitalclinic%')
                ->where(function ($q) {
                    $q->where('path', 'Articulos.txt')
                        ->orWhereNull('path')
                        ->orWhere('path', '');
                })
                ->update([
                    'path' => 'Existencia/inventario.txt',
                    'updated_at' => now(),
                ]);
        };

        $updateTable(null);

        try {
            $updateTable('master_catalog');
        } catch (\Throwable) {
            // Silenciar si master_catalog no está configurado en este entorno
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Corrección de datos no reversible
    }
};
