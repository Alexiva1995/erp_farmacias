<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class AiCategorizeProductsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'products:ai-categorize {--batch=30 : Cantidad de productos por lote} {--limit=0 : Límite de productos a procesar (0 = todos)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clasifica los productos pendientes de categoría usando Inteligencia Artificial (Gemini)';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $geminiClient = app(\App\Services\Ai\GeminiClientService::class);
        if (!$geminiClient->isConfigured()) {
            $this->error('No hay API Key de Gemini configurada en BD. Configúrala en Configuración → Inteligencia Artificial.');
            return 1;
        }

        $categories = \App\Models\Category::forInventory()->get();
        if ($categories->isEmpty()) {
            $this->error('No existen categorías de inventario. Ejecuta primero categories:renew-ecommerce.');
            return 1;
        }

        $categoryListString = $categories->map(fn($c) => "ID {$c->id}: {$c->name}")->implode("\n");

        $batchSize = (int) $this->option('batch');
        $limit = (int) $this->option('limit');

        $query = \App\Models\Product::whereNull('category_id');

        if ($limit > 0) {
            $query->limit($limit);
        }

        $totalPending = $query->count();
        if ($totalPending === 0) {
            $this->info('No hay productos pendientes de categorizar.');
            return 0;
        }

        $this->info("Productos pendientes por categorizar con IA: {$totalPending}");

        $processed = 0;

        while (true) {
            $products = \App\Models\Product::whereNull('category_id')
                ->take($batchSize)
                ->get(['id', 'name', 'active_ingredient', 'description']);

            if ($products->isEmpty()) {
                break;
            }

            $productsPayload = $products->map(fn($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'active_ingredient' => $p->active_ingredient,
            ])->values()->toArray();

            $prompt = "Actúa como un Farmacéutico Experto y Categorizador de E-commerce Farmacéutico.
A continuación tienes la lista oficial de categorías disponibles con sus IDs:
{$categoryListString}

Analiza la siguiente lista de productos y clasifica CADA UNO en el category_id más exacto y apropiado según su uso médico, principio activo o propósito comercial:
" . json_encode($productsPayload, JSON_UNESCAPED_UNICODE) . "

IMPORTANTE: Responde ÚNICAMENTE un JSON válido (sin markdown, sin bloques ```json, solo texto plano JSON) con un array de objetos con formato exacto:
[{\"id\": 1001, \"category_id\": 3}, ...]";

            $result = $geminiClient->generateContent([
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.1,
                    'responseMimeType' => 'application/json',
                ],
            ], null, 45, true);

            if ($result['ok'] && is_array($result['json'])) {
                foreach ($result['json'] as $item) {
                    if (!empty($item['id']) && !empty($item['category_id'])) {
                        \App\Models\Product::where('id', $item['id'])
                            ->update(['category_id' => $item['category_id']]);
                    }
                }
                $processed += count($result['json']);
                $this->info("Procesados con IA ({$result['model_used']}): {$processed} / {$totalPending}");
                $success = true;
            } else {
                $this->error('Error en Gemini API: ' . ($result['error'] ?? 'Sin respuesta válida.'));
                \Illuminate\Support\Facades\Log::error('AiCategorizeProductsCommand Gemini error: ' . ($result['error'] ?? 'desconocido'));
                $success = false;
            }

            if (!$success && ($status === 400 || $status === 401 || $status === 403)) {
                $this->error("Proceso abortado por error de credenciales en Gemini API.");
                return 1;
            }

            sleep(1);
        }

        $this->info("Categorización con IA finalizada. Total asignados: {$processed}");
        return 0;
    }
}
