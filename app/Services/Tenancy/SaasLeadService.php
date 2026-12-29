<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasLeadRepositoryInterface;
use App\Contracts\Tenancy\SaasLeadServiceInterface;
use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadPriorityEnum;
use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasLead;
use App\Support\VenezuelaCityStateMap;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SaasLeadService implements SaasLeadServiceInterface
{
    public function __construct(
        protected SaasLeadRepositoryInterface $repository
    ) {
    }

    public function list(array $filters, int $perPage = 25, string $sortBy = 'created_at', string $sortDir = 'desc'): array
    {
        $safePerPage = max(1, min(100, $perPage));

        return [
            'paginator' => $this->repository->paginate($filters, $safePerPage, $sortBy, $sortDir),
            'metrics' => $this->repository->getMetrics($filters),
        ];
    }

    public function getExportRows(array $filters): Collection
    {
        return $this->repository->getForExport($filters);
    }

    public function cities(?int $sellerId = null, array $states = []): array
    {
        return $this->repository->getCities($sellerId, $states)
            ->map(static fn ($row): array => [
                'key' => (string) $row->city_key,
                'city' => (string) $row->city,
                'count' => (int) $row->aggregate,
            ])
            ->values()
            ->all();
    }

    public function states(?int $sellerId = null): array
    {
        return $this->repository->getStates($sellerId)
            ->map(static fn ($row): array => [
                'key' => (string) $row->state_key,
                'state' => $row->state_key === '__none__' ? 'Sin estado' : (string) $row->state_key,
                'count' => (int) $row->aggregate,
            ])
            ->sortBy(static fn (array $row): string => $row['key'] === '__none__' ? 'zzzz' : mb_strtolower($row['state']))
            ->values()
            ->all();
    }

    public function create(array $data): SaasLead
    {
        $payload = $this->normalizePayload($data, 'manual');

        // Registro nuevo: si no trae contacto previo, queda sin fecha de último contacto
        return $this->repository->create($payload);
    }

    public function update(int $id, array $data): SaasLead
    {
        $lead = $this->findOrFail($id);
        $payload = $this->normalizePayload($data, (string) ($lead->source ?? 'manual'), true);
        $payload = $this->applyContactTimestamp($lead, $payload);
        $payload['manually_edited_at'] = now();

        return $this->repository->update($lead, $payload);
    }

    public function quickUpdate(int $id, array $data): SaasLead
    {
        $lead = $this->findOrFail($id);
        $allowed = [];

        if (array_key_exists('status', $data)) {
            $allowed['status'] = $this->normalizeStatus((string) $data['status']);
        }

        if (array_key_exists('priority', $data)) {
            $allowed['priority'] = $this->normalizePriority((string) $data['priority']);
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

        $allowed = $this->applyContactTimestamp($lead, $allowed);
        $allowed['manually_edited_at'] = now();

        return $this->repository->update($lead, $allowed);
    }

    public function addNote(int $id, string $body, string $authorName): SaasLead
    {
        $lead = $this->findOrFail($id);
        $text = trim(preg_replace('/\s+/u', ' ', $body) ?? $body);

        $entry = sprintf('[%s] %s: %s', now()->format('Y-m-d H:i'), $authorName, $text);
        $current = trim((string) $lead->notes);
        $merged = $current === '' ? $entry : $current . "\n" . $entry;

        // Registrar una nota implica actividad comercial y edición manual sobre el lead
        return $this->repository->update($lead, [
            'notes' => $merged,
            'last_contact_at' => now(),
            'manually_edited_at' => now(),
        ]);
    }

    public function syncStatesFromCities(): array
    {
        $updated = 0;
        $skipped = 0;
        $total = 0;

        SaasLead::query()
            ->select(['id', 'city', 'city_key', 'state_name'])
            ->where(function ($q): void {
                $q->whereNull('state_name')->orWhere('state_name', '');
            })
            ->where(function ($q): void {
                $q->whereNotNull('city_key')->orWhereNotNull('city');
            })
            ->chunkById(500, function ($leads) use (&$updated, &$skipped, &$total): void {
                foreach ($leads as $lead) {
                    $total++;
                    $state = VenezuelaCityStateMap::resolveState($lead->city_key ?: $lead->city);
                    if ($state === null) {
                        $skipped++;
                        continue;
                    }

                    $lead->update(['state_name' => $state]);
                    $updated++;
                }
            });

        return [
            'updated' => $updated,
            'skipped' => $skipped,
            'total' => $total,
        ];
    }

    public function delete(int $id): bool
    {
        $lead = $this->findOrFail($id);

        return $this->repository->delete($lead);
    }

    public function importFromJson(
        array $items,
        string $defaultChannel = 'whatsapp',
        string $defaultStatus = 'sin_contactar',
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

                $payload = $this->mapImportRow($raw, $safeDefaultChannel, $safeDefaultStatus);

                // Si no viene ninguno de los identificadores principales, omitimos la fila
                if ($payload['pharmacy_name'] === null && $payload['owner_name'] === null && $payload['phone'] === null) {
                    $skipped++;
                    $errors[] = 'Fila #' . ($index + 1) . ': sin negocio, contacto ni teléfono.';
                    continue;
                }

                $existing = $this->findExistingLead($payload);

                if ($existing !== null) {
                    // Solo actualizar duplicados que nunca han sido editados manualmente ni contactados
                    if ($existing->manually_edited_at !== null || $existing->last_contact_at !== null) {
                        $skipped++;
                        continue;
                    }

                    // Conserva valores previos cuando el JSON trae null; nunca retrocede estado ni notas
                    $merge = [];
                    foreach ($payload as $field => $value) {
                        if (in_array($field, ['status', 'priority', 'notes', 'source', 'channel'], true)) {
                            continue;
                        }
                        $merge[$field] = $value ?? $existing->{$field};
                    }
                    $this->repository->update($existing, $merge);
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
     * Traduce una fila del JSON (claves en español o inglés) al payload de la tabla.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    protected function mapImportRow(array $raw, string $defaultChannel, string $defaultStatus): array
    {
        $pick = fn (array $keys) => $this->emptyToNull($this->firstKey($raw, $keys));

        $phone = $pick(['phone', 'telefono', 'teléfono']);
        $cityData = $this->normalizeCity($pick(['city', 'ciudad']));

        $notes = $raw['notes'] ?? $raw['notas'] ?? null;
        if (is_array($notes)) {
            $lines = [];
            foreach ($notes as $note) {
                if (is_array($note)) {
                    $text = trim((string) ($note['texto'] ?? $note['text'] ?? ''));
                    $date = trim((string) ($note['fecha'] ?? $note['date'] ?? ''));
                    if ($text !== '') {
                        $lines[] = $date !== '' ? sprintf('[%s] %s', $date, $text) : $text;
                    }
                } elseif (trim((string) $note) !== '') {
                    $lines[] = trim((string) $note);
                }
            }
            $notes = $lines === [] ? null : implode("\n", $lines);
        }

        $extra = $raw['extra'] ?? null;

        return [
            'external_id' => $pick(['id', 'external_id']),
            'pharmacy_name' => $pick(['pharmacy_name', 'negocio', 'farmacia']),
            'owner_name' => $this->cleanDisplayName($this->firstKey($raw, ['owner_name', 'contacto_nombre', 'dueno', 'dueño'])),
            'legal_representative' => $this->cleanDisplayName($this->firstKey($raw, ['legal_representative', 'representante_legal'])),
            'phone' => $phone,
            'phone_normalized' => $this->normalizePhone($phone),
            'phone_secondary' => $pick(['phone_secondary', 'telefono_secundario']),
            'whatsapp' => $pick(['whatsapp']),
            'email' => $pick(['email', 'correo']),
            'rif' => $pick(['rif']),
            'business_type' => $pick(['business_type', 'rubro']),
            'category' => $pick(['category', 'categoria']),
            'chain' => $pick(['chain', 'cadena']),
            'state_name' => $pick(['state_name', 'estado_geo']) ?? VenezuelaCityStateMap::resolveState($cityData['key'] ?? $cityData['city']),
            'city' => $cityData['city'],
            'city_key' => $cityData['key'],
            'zone' => $pick(['zone', 'zona']),
            'region' => $pick(['region']),
            'address' => $pick(['address', 'direccion', 'dirección']),
            'google_maps_url' => $pick(['google_maps_url', 'maps_url', 'google_maps', 'link_mapa', 'link_direccion']),
            'channel' => $this->normalizeChannel((string) ($this->firstKey($raw, ['channel', 'canal']) ?? $defaultChannel), $defaultChannel),
            'status' => $this->normalizeStatus((string) ($this->firstKey($raw, ['status', 'estado']) ?? $defaultStatus), $defaultStatus),
            'priority' => $this->normalizePriority((string) ($this->firstKey($raw, ['priority', 'prioridad']) ?? 'media')),
            'next_follow_up_at' => $pick(['next_follow_up_at', 'proximo_seguimiento']),
            'last_contact_at' => $pick(['last_contact_at', 'ultimo_contacto']),
            'notes' => $this->emptyToNull($notes),
            'extra' => is_array($extra) && $extra !== [] ? $extra : null,
            'source' => $pick(['source']) ?? 'json_import',
        ];
    }

    /**
     * Primer valor presente entre varias claves posibles.
     *
     * @param array<string, mixed> $raw
     * @param array<int, string> $keys
     */
    protected function firstKey(array $raw, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $raw) && $raw[$key] !== null && $raw[$key] !== '') {
                return $raw[$key];
            }
        }

        return null;
    }

    /**
     * Buscar prospecto existente por id externo, teléfono normalizado o coincidencia exacta de nombre.
     *
     * @param array<string, mixed> $payload
     */
    protected function findExistingLead(array $payload): ?SaasLead
    {
        if ($payload['external_id'] !== null) {
            $found = $this->repository->findByExternalId((string) $payload['external_id']);
            if ($found !== null) {
                return $found;
            }
        }

        $name = $payload['pharmacy_name'];
        $rif = $payload['rif'];

        // RIF + nombre identifica sucursales distintas de un mismo RIF
        if ($rif !== null && $name !== null) {
            return SaasLead::query()
                ->where('rif', $rif)
                ->whereRaw('LOWER(pharmacy_name) = ?', [mb_strtolower($name)])
                ->first();
        }

        if ($payload['phone_normalized'] !== null) {
            return $this->repository->findByNormalizedPhone($payload['phone_normalized']);
        }

        if ($name !== null) {
            return SaasLead::query()
                ->whereRaw('LOWER(pharmacy_name) = ?', [mb_strtolower($name)])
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
     * Actualiza la fecha de último contacto cuando el estado sale de "sin contactar".
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function applyContactTimestamp(SaasLead $lead, array $payload): array
    {
        if (!isset($payload['status']) || array_key_exists('last_contact_at', $payload)) {
            return $payload;
        }

        $current = $lead->status instanceof SaasLeadStatusEnum ? $lead->status->value : (string) $lead->status;
        if ($payload['status'] !== $current && $payload['status'] !== SaasLeadStatusEnum::SIN_CONTACTAR->value) {
            $payload['last_contact_at'] = now();
        }

        return $payload;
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

        $textFields = [
            'pharmacy_name', 'phone_secondary', 'whatsapp', 'email', 'rif', 'business_type',
            'category', 'chain', 'state_name', 'zone', 'region', 'address', 'google_maps_url', 'notes',
            'current_system', 'main_pain_point', 'main_objection', 'next_follow_up_at', 'demo_scheduled_at',
        ];
        foreach ($textFields as $field) {
            if (!$isUpdate || array_key_exists($field, $data)) {
                $payload[$field] = $this->emptyToNull($data[$field] ?? null);
            }
        }

        if (!$isUpdate || array_key_exists('owner_name', $data)) {
            $payload['owner_name'] = $this->cleanDisplayName($data['owner_name'] ?? null);
        }

        if (!$isUpdate || array_key_exists('legal_representative', $data)) {
            $payload['legal_representative'] = $this->cleanDisplayName($data['legal_representative'] ?? null);
        }

        if (!$isUpdate || array_key_exists('phone', $data)) {
            $phone = $this->emptyToNull($data['phone'] ?? null);
            $payload['phone'] = $phone;
            $payload['phone_normalized'] = $this->normalizePhone($phone);
        }

        if (!$isUpdate || array_key_exists('city', $data)) {
            $cityData = $this->normalizeCity($this->emptyToNull($data['city'] ?? null));
            $payload['city'] = $cityData['city'];
            $payload['city_key'] = $cityData['key'];

            // Resolver automáticamente el estado de Venezuela si no fue indicado explícitamente
            if (empty($payload['state_name']) && $cityData['key'] !== null) {
                $resolvedState = VenezuelaCityStateMap::resolveState($cityData['key']);
                if ($resolvedState !== null) {
                    $payload['state_name'] = $resolvedState;
                }
            }
        }

        if (!$isUpdate || array_key_exists('channel', $data)) {
            $payload['channel'] = $this->normalizeChannel((string) ($data['channel'] ?? SaasLeadChannelEnum::WHATSAPP->value));
        }

        if (!$isUpdate || array_key_exists('status', $data)) {
            $payload['status'] = $this->normalizeStatus((string) ($data['status'] ?? SaasLeadStatusEnum::SIN_CONTACTAR->value));
        }

        if (!$isUpdate || array_key_exists('priority', $data)) {
            $payload['priority'] = $this->normalizePriority((string) ($data['priority'] ?? SaasLeadPriorityEnum::MEDIA->value));
        }

        if (!$isUpdate || array_key_exists('seller_id', $data)) {
            $payload['seller_id'] = isset($data['seller_id']) && $data['seller_id'] !== '' ? (int) $data['seller_id'] : null;
        }

        if (!$isUpdate) {
            $payload['source'] = $this->emptyToNull($data['source'] ?? null) ?? $defaultSource;
        }

        return $payload;
    }

    /**
     * Normaliza una ciudad: nombre presentable y clave sin tildes/mayúsculas para filtros sin duplicados.
     *
     * @return array{city: ?string, key: ?string}
     */
    protected function normalizeCity(?string $city): array
    {
        if ($city === null) {
            return ['city' => null, 'key' => null];
        }

        $clean = trim(preg_replace('/\s+/u', ' ', $city) ?? $city);
        $key = Str::slug(Str::ascii($clean));
        if ($key === '') {
            return ['city' => null, 'key' => null];
        }

        // Reutiliza el nombre ya registrado para la misma clave (respeta tildes correctas)
        $existing = SaasLead::query()->where('city_key', $key)->value('city');

        return [
            'city' => $existing ?? $this->presentableCity($clean),
            'key' => $key,
        ];
    }

    /**
     * Formatea nombres en mayúsculas (o minúsculas) como título, respetando conectores.
     */
    protected function presentableCity(string $city): string
    {
        if ($city !== mb_strtoupper($city) && $city !== mb_strtolower($city)) {
            return $city;
        }

        $small = ['de', 'del', 'la', 'las', 'los', 'el', 'y'];
        $words = array_map(
            static fn (string $w, int $i): string => ($i > 0 && in_array(mb_strtolower($w), $small, true))
                ? mb_strtolower($w)
                : mb_convert_case($w, MB_CASE_TITLE, 'UTF-8'),
            explode(' ', $city),
            array_keys(explode(' ', $city))
        );

        return implode(' ', $words);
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
     * Normaliza el estado aceptando los valores nuevos, los heredados y etiquetas en español.
     */
    protected function normalizeStatus(string $value, string $fallback = 'sin_contactar'): string
    {
        $normalized = str_replace([' ', '-'], '_', mb_strtolower(trim($value)));

        return match ($normalized) {
            'sin_contactar' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
            'contactado', 'contacted' => SaasLeadStatusEnum::CONTACTADO->value,
            'en_seguimiento', 'seguimiento', 'installed', 'instalado' => SaasLeadStatusEnum::EN_SEGUIMIENTO->value,
            'demo_agendada', 'demo', 'demostracion', 'demostración' => SaasLeadStatusEnum::DEMO_AGENDADA->value,
            'cliente', 'paying', 'pagando', 'activo' => SaasLeadStatusEnum::CLIENTE->value,
            'descartado' => SaasLeadStatusEnum::DESCARTADO->value,
            default => in_array($fallback, SaasLeadStatusEnum::values(), true)
                ? $fallback
                : SaasLeadStatusEnum::SIN_CONTACTAR->value,
        };
    }

    /**
     * Normaliza la prioridad comercial (por defecto "media").
     */
    protected function normalizePriority(string $value): string
    {
        $normalized = mb_strtolower(trim($value));

        return in_array($normalized, SaasLeadPriorityEnum::values(), true)
            ? $normalized
            : SaasLeadPriorityEnum::MEDIA->value;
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
