<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Suppliers\DronenaApiServiceInterface;
use App\Models\SupplierConnection;
use Illuminate\Console\Command;

class TestDronenaApiCommand extends Command
{
    protected $signature = 'dronena:api-test
        {--supplier-id= : ID del proveedor en BD con conexión API/HTTP}
        {--host= : URL base temporal (ej. http://test.dronena.com:8083)}
        {--user= : Usuario temporal para SEG001}
        {--pass= : Contraseña temporal para SEG001}
        {--client= : Código de cliente asignado por Droguería Nena}
        {--branch=DN : Código de sede (DN o DC)}
        {--date= : Fecha para consultar facturas (YYYY-MM-DD)}
        {--with-catalog : Probar también descarga de catálogo PRD001 e inventario PRD002}
        {--with-invoices : Probar también facturas del día VNT003}
        {--with-statement : Probar también estado de cuenta COB001}';

    protected $description = 'Prueba conectividad y endpoints de la API REST oficial de Droguería Nena (paralela al FTP)';

    public function handle(DronenaApiServiceInterface $dronenaApi): int
    {
        try {
            $connection = $this->resolveConnection($dronenaApi);
            $branch = (string) ($this->option('branch') ?: config('dronena.default_branch', 'DN'));

            $this->info('1. Probando autenticación (SEG001), sedes (VNT006) e info de cliente (CLI001)...');
            $test = $dronenaApi->testConnection($connection);

            $this->table(
                ['Campo', 'Valor'],
                [
                    ['URL Base', (string) $test['base_url']],
                    ['Código Cliente', (string) $test['client_code']],
                    ['Sede', (string) $test['default_branch']],
                    ['ID Usuario', (string) ($test['user_id'] ?? '')],
                    ['Clase Usuario', (string) ($test['user_class'] ?? '')],
                    ['Sedes detectadas', (string) count($test['branches'] ?? [])],
                    ['Nombre Cliente', (string) ($test['client']['nombre'] ?? 'N/D')],
                    ['RIF', (string) ($test['client']['rif'] ?? 'N/D')],
                ]
            );

            if ($this->option('with-catalog')) {
                $this->info('2. Probando catálogo (PRD001) e inventario v2 (PRD002)...');
                $catalog = $dronenaApi->getCatalog($connection);
                $inventory = $dronenaApi->getInventory($connection, $branch);
                $this->line('   - Catálogo PRD001: ' . count($catalog) . ' productos');
                $this->line('   - Inventario PRD002: ' . count($inventory) . ' registros');
            }

            if ($this->option('with-invoices')) {
                $date = $this->option('date') ? (string) $this->option('date') : null;
                $this->info('3. Probando facturas del día (VNT003)...');
                $invoices = $dronenaApi->getDailyInvoices($connection, $date, $branch);
                $this->line('   - Facturas encontradas: ' . count($invoices));
            }

            if ($this->option('with-statement')) {
                $this->info('4. Probando estado de cuenta (COB001)...');
                $statement = $dronenaApi->getAccountStatement($connection);
                $this->line('   - Saldo total: ' . number_format((float) $statement['saldo'], 2));
                $this->line('   - Saldo vencido: ' . number_format((float) $statement['saldo_vencido'], 2));
                $this->line('   - Movimientos: ' . count($statement['movimientos'] ?? []));
            }

            $this->info('Prueba de API Droguería Nena finalizada correctamente.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Error en prueba de API Droguería Nena: ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Resuelve conexión desde opciones CLI o desde base de datos.
     */
    protected function resolveConnection(DronenaApiServiceInterface $dronenaApi): SupplierConnection
    {
        $user = $this->option('user');
        $pass = $this->option('pass');

        if (!empty($user) && !empty($pass)) {
            $connection = new SupplierConnection();
            $connection->type = 'api';
            $connection->host = (string) ($this->option('host') ?: config('dronena.base_url', 'http://test.dronena.com:8083'));
            $connection->username = (string) $user;
            $connection->password = (string) $pass;
            $connection->client_code = (string) ($this->option('client') ?: $user);
            $connection->structure = [
                'branch_code' => (string) ($this->option('branch') ?: 'DN'),
            ];

            return $connection;
        }

        $supplierId = $this->option('supplier-id');

        return $dronenaApi->resolveApiConnection($supplierId !== null ? (int) $supplierId : null);
    }
}
