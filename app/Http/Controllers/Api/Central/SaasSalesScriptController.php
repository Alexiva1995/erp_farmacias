<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\StoreSaasSalesScriptRequest;
use App\Http\Requests\Central\UpdateSaasSalesScriptRequest;
use App\Http\Resources\Central\SaasSalesScriptResource;
use App\Models\SaasSalesScript;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SaasSalesScriptController extends Controller
{
    /**
     * Listar plantillas comerciales de WhatsApp (solo activas para asesores).
     */
    public function index(Request $request): JsonResponse
    {
        $onlyActive = $request->boolean('only_active', false);

        $query = SaasSalesScript::query()
            ->select(['id', 'title', 'stage', 'body', 'media_url', 'is_active', 'sort_order', 'updated_at'])
            ->orderBy('sort_order')
            ->orderBy('id');

        if ($onlyActive) {
            $query->where('is_active', true);
        }

        return response()->json([
            'data' => SaasSalesScriptResource::collection($query->limit(100)->get()),
        ]);
    }

    /**
     * Crear una nueva plantilla de WhatsApp.
     */
    public function store(StoreSaasSalesScriptRequest $request): JsonResponse
    {
        $data = $request->validated();
        $script = SaasSalesScript::query()->create([
            'title' => trim((string) $data['title']),
            'stage' => (string) $data['stage'],
            'body' => (string) $data['body'],
            'media_url' => !empty($data['media_url']) ? trim((string) $data['media_url']) : null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : 0,
        ]);

        return response()->json([
            'message' => 'Plantilla creada correctamente.',
            'data' => new SaasSalesScriptResource($script),
        ], 201);
    }

    /**
     * Actualizar una plantilla de WhatsApp existente.
     */
    public function update(UpdateSaasSalesScriptRequest $request, int $id): JsonResponse
    {
        $script = SaasSalesScript::query()->findOrFail($id);
        $data = $request->validated();

        if (array_key_exists('media_url', $data)) {
            $data['media_url'] = !empty($data['media_url']) ? trim((string) $data['media_url']) : null;
        }

        $script->update($data);

        return response()->json([
            'message' => 'Plantilla actualizada.',
            'data' => new SaasSalesScriptResource($script->refresh()),
        ]);
    }

    /**
     * Eliminar una plantilla de WhatsApp.
     */
    public function destroy(int $id): JsonResponse
    {
        $script = SaasSalesScript::query()->findOrFail($id);
        $script->delete();

        return response()->json([
            'message' => 'Plantilla eliminada.',
        ]);
    }
}
