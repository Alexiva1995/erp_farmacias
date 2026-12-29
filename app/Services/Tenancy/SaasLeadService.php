<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasLeadRepositoryInterface;
use App\Contracts\Tenancy\SaasLeadServiceInterface;
use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasLead;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SaasLeadService implements SaasLeadServiceInterface
{
    public function __construct(
        protected SaasLeadRepositoryInterface $repository
    ) {
    }

    public function list(array $filters, int $perPage = 25, string $sortBy = 'created_at', string $sortDir = 'desc'): array
    {
        $safePerPage = max(1, min(100, $perPage));
        $sellerId = isset($filters['seller_id']) && $filters['seller_id'] !== '' && $filters['seller_id'] !== 'all'
            ? (int) $filters['seller_id']
            : null;

        return [
            'paginator' => $this->repository->paginate($filters, $safePerPage, $sortBy, $sortDir),
            'metrics' => $this->repository->getMetrics($sellerId),
        ];
    }

    public function getExportRows(array $filters): Collection
    {
        return $this->repository->getForExport($filters);
    }

    public function create(array $data): SaasLead
    {
        $payload = $this->normalizePayload($data, 'manual');

        return $this->repository->create($payload);
    }

    public function update(int $id, array $data): SaasLead
    {
        $lead = $this->findOrFail($id);
        $payload = $this->normalizePayload($data, (string) ($lead->source ?? 'manual'), true);

        return $this->repository->update($lead, $payload);
    }

    public function quickUpdate(int $id, array $data): SaasLead
    {
        $lead = $this->findOrFail($id);
        $allowed = [];

        if (array_key_exists('status', $data)) {
            $allowed['status'] = $this->normalizeStatus((string) $data['status']);
        }

        if (array_key_exists('channel', $data)) {
            $allowed['channel'] = $this->normalizeChannel((string) $data['channel']);
        }

        if (array_key_exists('next_follow_up_at', $data)) {
            $allowed['next_follow_up_at'] = $this->emptyToNull($data['next_follow_up_at']);
        }

        if (array_key_exists('pharmacy_name', $data)) {
            $allowed['pharmacy_name'] = $this->emptyToNull($data['pharmacy_name']);
        }

        return $this->repository->update($lead, $allowed);
    }

    public function delete(int $id): bool
    {
        $lead = $this->findOrFail($id);

        return $this->repository->delete($lead);
    }

    public function importFromJson(
        array $items,
        string $defaultChannel = 'whatsapp',
        string $defaultStatus = 'contacted',
        bool $updateExisting = false
    ): array {
        $safeDefaultChannel = $this->normalizeChannel($defaultChannel);
        $safeDefaultStatus = $this->normalizeStatus($defaultStatus);

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        DB::connection($centralConn)->transaction(function () use (
            $items,
            $safeDefaultChannel,
            $safeDefaultStatus,
            $updateExisting,
            &$created,
            &$updated,
            &$skipped,
            &$errors
        ): void {
            foreach ($items as $index => $raw) {
                if (!is_array($raw)) {
                    $skipped++;
                    $errors[] = 'Fila #' . ($index + 1) . ': formato inválido.';
                    continue;
                }

                // Acepta claves en inglés (estándar API) o español (exportaciones/hojas manuales)
                $pharmacyName = $this->emptyToNull($raw['pharmacy_name'] ?? $raw['farmacia'] ?? null);
                $ownerName = $this->cleanDisplayName($raw['owner_name'] ?? $raw['dueno'] ?? $raw['dueño'] ?? null);
                $phone = $this->emptyToNull($raw['phone'] ?? $raw['telefono'] ?? $raw['teléfono'] ?? null);
                $phoneNormalized = $this->normalizePhone($phone);
                $channel = $this->normalizeChannel((string) ($raw['channel'] ?? $raw['canal'] ?? $safeDefaultChannel), $safeDefaultChannel);
                $status = $this->normalizeStatus((string) ($raw['status'] ?? $raw['estado'] ?? $safeDefaultStatus), $safeDefaultStatus);
                $nextFollowUpAt = $this->emptyToNull($raw['next_follow_up_at'] ?? $raw['proximo_seguimiento'] ?? null);
                $notes = $this->emptyToNull($raw['notes'] ?? $raw['notas'] ?? null);
                $source = $this->emptyToNull($raw['source'] ?? null) ?? 'whatsapp_json';

                // Si no viene ninguno de los tres identificadores principales, omitimos la fila
                if ($pharmacyName === null && $ownerName === null && $phone === null) {
                    $skipped++;
                    $errors[] = 'Fila #' . ($index + 1) . ': sin farmacia, dueño ni teléfono.';
                    continue;
                }

                $existing = $this->findExistingLead($phoneNormalized, $pharmacyName, $ownerName);

                $payload = [
                    'pharmacy_name' => $pharmacyName,
                    'owner_name' => $ownerName,
                    'phone' => $phone,
                    'phone_normalized' => $phoneNormalized,
                    'channel' => $channel,
                    'status' => $status,
                    'next_follow_up_at' => $nextFollowUpAt,
                    'notes' => $notes,
                    'source' => $source,
                ];

                if ($existing !== null) {
                    if (!$updateExisting) {
                        $skipped++;
                        continue;
                    }

                    // Conserva valores previos si el JSON trae null en campos complementarios
                    $mergePayload = [
                        'pharmacy_name' => $pharmacyName ?? $existing->pharmacy_name,
                        'owner_name' => $ownerName ?? $existing->owner_name,
                        'phone' => $phone ?? $existing->phone,
                        'phone_normalized' => $phoneNormalized ?? $existing->phone_normalized,
                        'channel' => $channel,
                        'status' => $status,
                        'next_follow_up_at' => $nextFollowUpAt ?? $existing->next_follow_up_at?->format('Y-m-d'),
                        'notes' => $notes ?? $existing->notes,
                    ];

                    $this->repository->update($existing, $mergePayload);
                    $updated++;
                    continue;
                }

                $this->repository->create($payload);
                $created++;
            }
        });

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'total' => count($items),
            'errors' => array_slice($errors, 0, 20),
        ];
    }

    /**
     * Buscar prospecto existente por teléfono normalizado o coincidencia exacta de nombre.
     */
    protected function findExistingLead(?string $phoneNormalized, ?string $pharmacyName, ?string $ownerName): ?SaasLead
    {
        if ($phoneNormalized !== null) {
            return $this->repository->findByNormalizedPhone($phoneNormalized);
        }

        if ($pharmacyName !== null) {
            return SaasLead::query()
                ->whereRaw('LOWER(pharmacy_name) = ?', [mb_strtolower($pharmacyName)])
                ->first();
        }

        if ($ownerName !== null) {
            return SaasLead::query()
                ->whereRaw('LOWER(owner_name) = ?', [mb_strtolower($ownerName)])
                ->whereNull('phone_normalized')
                ->first();
        }

        return null;
    }

    /**
     * Buscar un registro o lanzar excepción estándar de modelo no encontrado.
     */
    protected function findOrFail(int $id): SaasLead
    {
        $lead = $this->repository->findById($id);
        if ($lead === null) {
            throw (new ModelNotFoundException())->setModel(SaasLead::class, [$id]);
        }

        return $lead;
    }

    /**
     * Normaliza datos de entrada para crear o actualizar un potencial cliente.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function normalizePayload(array $data, string $defaultSource, bool $isUpdate = false): array
    {
        $payload = [];

        if (!$isUpdate || array_key_exists('pharmacy_name', $data)) {
            $payload['pharmacy_name'] = $this->emptyToNull($data['pharmacy_name'] ?? null);
        }

        if (!$isUpdate || array_key_exists('owner_name', $data)) {
            $payload['owner_name'] = $this->cleanDisplayName($data['owner_name'] ?? null);
        }

        if (!$isUpdate || array_key_exists('phone', $data)) {
            $phone = $this->emptyToNull($data['phone'] ?? null);
            $payload['phone'] = $phone;
            $payload['phone_normalized'] = $this->normalizePhone($phone);
        }

        if (!$isUpdate || array_key_exists('channel', $data)) {
            $payload['channel'] = $this->normalizeChannel((string) ($data['channel'] ?? SaasLeadChannelEnum::WHATSAPP->value));
        }

        if (!$isUpdate || array_key_exists('status', $data)) {
            $payload['status'] = $this->normalizeStatus((string) ($data['status'] ?? SaasLeadStatusEnum::CONTACTED->value));
        }

        if (!$isUpdate || array_key_exists('next_follow_up_at', $data)) {
            $payload['next_follow_up_at'] = $this->emptyToNull($data['next_follow_up_at'] ?? null);
        }

        if (!$isUpdate || array_key_exists('seller_id', $data)) {
            $payload['seller_id'] = isset($data['seller_id']) && $data['seller_id'] !== '' ? (int) $data['seller_id'] : null;
        }

        if (!$isUpdate || array_key_exists('notes', $data)) {
            $payload['notes'] = $this->emptyToNull($data['notes'] ?? null);
        }

        if (!$isUpdate || array_key_exists('current_system', $data)) {
            $payload['current_system'] = $this->emptyToNull($data['current_system'] ?? null);
        }

        if (!$isUpdate || array_key_exists('main_pain_point', $data)) {
            $payload['main_pain_point'] = $this->emptyToNull($data['main_pain_point'] ?? null);
        }

        if (!$isUpdate || array_key_exists('main_objection', $data)) {
            $payload['main_objection'] = $this->emptyToNull($data['main_objection'] ?? null);
        }

        if (!$isUpdate || array_key_exists('demo_scheduled_at', $data)) {
            $payload['demo_scheduled_at'] = $this->emptyToNull($data['demo_scheduled_at'] ?? null);
        }

        if (!$isUpdate) {
            $payload['source'] = $this->emptyToNull($data['source'] ?? null) ?? $defaultSource;
        }

        return $payload;
    }

    /**
     * Normaliza el canal aceptando valores en inglés o etiquetas en español.
     */
    protected function normalizeChannel(string $value, string $fallback = 'whatsapp'): string
    {
        $normalized = mb_strtolower(trim($value));

        return match ($normalized) {
            'referred', 'referido' => SaasLeadChannelEnum::REFERRED->value,
            'whatsapp', 'ws', 'wsp' => SaasLeadChannelEnum::WHATSAPP->value,
            'ads', 'publicidad', 'ad', 'meta', 'instagram' => SaasLeadChannelEnum::ADS->value,
            'visit', 'visita', 'presencial' => SaasLeadChannelEnum::VISIT->value,
            default => in_array($fallback, SaasLeadChannelEnum::values(), true)
                ? $fallback
                : SaasLeadChannelEnum::WHATSAPP->value,
        };
    }

    /**
     * Normaliza el estado aceptando valores en inglés o etiquetas en español.
     */
    protected function normalizeStatus(string $value, string $fallback = 'contacted'): string
    {
        $normalized = mb_strtolower(trim($value));

        return match ($normalized) {
            'contacted', 'contactado' => SaasLeadStatusEnum::CONTACTED->value,
            'demo', 'demostracion', 'demostración' => SaasLeadStatusEnum::DEMO->value,
            'installed', 'instalado' => SaasLeadStatusEnum::INSTALLED->value,
            'paying', 'pagando', 'activo', 'cliente' => SaasLeadStatusEnum::PAYING->value,
            default => in_array($fallback, SaasLeadStatusEnum::values(), true)
                ? $fallback
                : SaasLeadStatusEnum::CONTACTED->value,
        };
    }

    /**
     * Limpia el prefijo "~" de WhatsApp y espacios redundantes en nombres.
     */
    protected function cleanDisplayName(mixed $value): ?string
    {
        $text = $this->emptyToNull($value);
        if ($text === null) {
            return null;
        }

        $text = preg_replace('/^~\s*/u', '', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $trimmed = trim($text);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Extrae únicamente dígitos para deduplicar teléfonos sin importar el formato.
     */
    protected function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return $digits !== '' ? $digits : null;
    }

    /**
     * Convierte cadenas vacías en null.
     */
    protected function emptyToNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
