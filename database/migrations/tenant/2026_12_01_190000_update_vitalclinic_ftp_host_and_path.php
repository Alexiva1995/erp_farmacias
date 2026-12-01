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
        if (!Schema::hasTable('supplier_connections')) {
            return;
        }

        // Actualizar servidor FTP obsoleto de Vitalclinic (ftp1 / IP antigua -> ftp3)
        DB::table('supplier_connections')
            ->where('type', 'ftp')
            ->whereIn('host', ['ftp1.vitalclinicdrogueria.com', '195.35.33.28'])
            ->update([
                'host' => 'ftp3.vitalclinicdrogueria.com',
                'updated_at' => now(),
            ]);

        // Actualizar ruta de inventario obsoleta de Vitalclinic (Articulos.txt -> Existencia/inventario.txt)
        DB::table('supplier_connections')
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
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Corrección de datos no reversible
    }
};
