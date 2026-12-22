<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Jobs\ProcessSupplierConnectionJob;
use App\Http\Requests\Suppliers\SupplierPublicUploadRequest;
use Illuminate\Http\Request;
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\Storage;

class SupplierPublicUploadController extends Controller
{
    /**
     * Obtener información del proveedor mediante el token público.
     */
    public function show($token)
    {
        $supplier = Supplier::where('public_token', $token)->first();

        if (!$supplier || $supplier->is_active === false) {
            return ApiResponse::error('Enlace no válido o el proveedor se encuentra desactivado.', 404);
        }

        if ($supplier->type && $supplier->type !== \App\Enums\SupplierType::DROGUERIA && $supplier->type !== 'drogueria') {
            return ApiResponse::error('El proveedor no es de tipo mercancía/droguería.', 404);
        }

        $connection = $supplier->connections()->first();

        $latestExchangeRate = \App\Models\ExchangeRate::orderByDesc('created_at')
            ->where('currency_code', 'BS')
            ->first();

        return ApiResponse::success([
            'name' => $supplier->name,
            'id' => $supplier->id,
            'last_upload' => $connection?->last_connection,
            'exchange_rate' => $latestExchangeRate ? (float) $latestExchangeRate->rate : null,
            'has_secondary_structure' => !empty($connection?->secondary_structure),
        ]);
    }

    /**
     * Procesar la carga del archivo Excel desde el portal público.
     */
    public function upload(SupplierPublicUploadRequest $request, $token)
    {
        $supplier = Supplier::where('public_token', $token)->first();

        if (!$supplier || $supplier->is_active === false) {
            return ApiResponse::error('El proveedor no existe o se encuentra desactivado.', 422);
        }

        if ($supplier->type && $supplier->type !== \App\Enums\SupplierType::DROGUERIA && $supplier->type !== 'drogueria') {
            return ApiResponse::error('Solo los proveedores de mercancía / droguería pueden cargar catálogos de productos.', 422);
        }

        $connection = $supplier->connections()->first();

        if (!$connection || empty($connection->structure)) {
            return ApiResponse::error('El proveedor no tiene una configuración de mapeo definida. Contacte con la farmacia.', 422);
        }

        try {
            $filesConfig = [];

            // Archivo principal (Siempre usa el mapeo principal)
            if ($request->hasFile('file')) {
                $path = $request->file('file')->store('temp', ['disk' => 'local']);
                $filesConfig[] = [
                    'path' => $path,
                    'column_map' => $connection->structure,
                    'format_type' => 'primary',
                ];
            }

            // Segundo archivo (Opcional - Puede usar mapeo secundario o principal)
            if ($request->hasFile('file_2')) {
                $path2 = $request->file('file_2')->store('temp', ['disk' => 'local']);
                $file2StructureChoice = $request->input('file_2_structure', 'secondary');

                $isSecondary = $file2StructureChoice === 'secondary' && !empty($connection->secondary_structure);
                $secondMap = $isSecondary
                    ? $connection->secondary_structure
                    : $connection->structure;

                $filesConfig[] = [
                    'path' => $path2,
                    'column_map' => $secondMap,
                    'format_type' => $isSecondary ? 'secondary' : 'primary',
                ];
            }

            if (empty($filesConfig)) {
                return ApiResponse::error('No se ha recibido ningún archivo.', 422);
            }
            
            // Despachar el Job con la configuración de archivos y tasa de cambio (SÍNCRONO)
            ProcessSupplierConnectionJob::dispatchSync(
                $supplier,
                null, // No hay usuario autenticado (es público)
                $filesConfig,
                $connection->structure,
                (float) $request->exchange_rate
            );

            return ApiResponse::success(null, 'Archivo(s) recibido(s) correctamente. El procesamiento ha finalizado.');
        } catch (\Exception $e) {
            return ApiResponse::error('Error al procesar el archivo: ' . $e->getMessage(), 500);
        }
    }
}
