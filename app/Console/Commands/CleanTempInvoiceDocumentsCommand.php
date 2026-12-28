<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Invoices\InvoicesJsonImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Elimina documentos temporales de facturas (PDF/fotos) con más de 24 horas sin confirmar.
 */
class CleanTempInvoiceDocumentsCommand extends Command
{
    protected $signature = 'invoices:clean-temp-documents {--hours=24 : Antigüedad mínima en horas para eliminar}';

    protected $description = 'Elimina PDFs e imágenes temporales de facturas analizadas con IA que no fueron confirmadas';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $cutoff = now()->subHours($hours)->getTimestamp();
        $disk = Storage::disk('local');
        $dir = InvoicesJsonImportService::TEMP_DOCS_DIR;

        if (!$disk->exists($dir)) {
            $this->info('No existe directorio de documentos temporales.');
            return self::SUCCESS;
        }

        $deleted = 0;
        foreach ($disk->files($dir) as $filePath) {
            $lastModified = $disk->lastModified($filePath);
            if ($lastModified <= $cutoff) {
                $disk->delete($filePath);
                $deleted++;
            }
        }

        $this->info("Documentos temporales eliminados: {$deleted}");

        return self::SUCCESS;
    }
}
