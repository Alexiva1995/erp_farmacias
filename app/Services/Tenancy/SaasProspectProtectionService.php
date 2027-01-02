<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Models\SaasLead;
use Carbon\Carbon;

class SaasProspectProtectionService
{
    public const PROTECTION_DAYS = 60;

    /**
     * Calcula la fecha automática de vencimiento de protección comercial (created_at + 60 días).
     */
    public function calculateProtectedUntil(?Carbon $baseDate = null): string
    {
        return ($baseDate ? $baseDate->copy() : now())
            ->startOfDay()
            ->addDays(self::PROTECTION_DAYS)
            ->toDateString();
    }

    /**
     * Normaliza un número telefónico o WhatsApp dejando solo dígitos para comparación de duplicados.
     */
    public function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        if (!$digits || strlen($digits) < 7) {
            return null;
        }

        // Comparar usando los últimos 10 dígitos para tolerar prefijos de país (+58, +57, etc.)
        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    /**
     * Normaliza el nombre de farmacia/negocio para detección de duplicados.
     */
    public function normalizeName(?string $name): string
    {
        if ($name === null) {
            return '';
        }

        $clean = mb_strtolower(trim($name));
        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;

        return $clean;
    }

    /**
     * Verifica si existe un prospecto con protección comercial activa (protected_until >= hoy)
     * coincidente por nombre de farmacia o número de WhatsApp/teléfono.
     *
     * @return array{blocked: bool, lead: array<string, mixed>|null, message: string|null}
     */
    public function checkActiveProtection(
        ?string $pharmacyName,
        ?string $whatsapp,
        ?int $excludeLeadId = null
    ): array {
        $today = Carbon::today()->toDateString();
        $normalizedPhone = $this->normalizePhone($whatsapp);
        $normalizedName = $this->normalizeName($pharmacyName);

        if ($normalizedPhone === null && $normalizedName === '') {
            return ['blocked' => false, 'lead' => null, 'message' => null];
        }

        $query = SaasLead::query()
            ->with(['seller:id,name,code'])
            ->select([
                'id',
                'pharmacy_name',
                'whatsapp',
                'phone',
                'phone_normalized',
                'seller_id',
                'protected_until',
                'status',
            ])
            ->whereNotNull('seller_id')
            ->whereNotNull('protected_until')
            ->whereDate('protected_until', '>=', $today)
            ->when($excludeLeadId !== null, static function ($q) use ($excludeLeadId): void {
                $q->where('id', '!=', $excludeLeadId);
            });

        $candidates = $query->get();

        foreach ($candidates as $candidate) {
            $candidateName = $this->normalizeName($candidate->pharmacy_name);
            $candidateWa = $this->normalizePhone($candidate->whatsapp ?: $candidate->phone_normalized ?: $candidate->phone);

            $nameMatches = $normalizedName !== '' && $candidateName !== '' && $normalizedName === $candidateName;
            $phoneMatches = $normalizedPhone !== null && $candidateWa !== null && $normalizedPhone === $candidateWa;

            if ($nameMatches || $phoneMatches) {
                $sellerName = $candidate->seller?->name ?? 'Vendedora asignada';
                $until = $candidate->protected_until?->toDateString() ?? $today;

                return [
                    'blocked' => true,
                    'lead' => [
                        'id' => $candidate->id,
                        'pharmacy_name' => $candidate->pharmacy_name,
                        'whatsapp' => $candidate->whatsapp ?: $candidate->phone,
                        'seller_id' => $candidate->seller_id,
                        'seller_name' => $sellerName,
                        'protected_until' => $until,
                    ],
                    'message' => sprintf(
                        'Prospecto protegido hasta %s. Asignado a %s.',
                        $until,
                        $sellerName
                    ),
                ];
            }
        }

        return ['blocked' => false, 'lead' => null, 'message' => null];
    }

    /**
     * Aplica automáticamente la ventana de protección de 60 días si el prospecto
     * tiene vendedora asignada y no posee fecha previa.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function applyProtectionIfSellerAssigned(array $payload, ?Carbon $createdAt = null): array
    {
        if (!empty($payload['seller_id']) && empty($payload['protected_until'])) {
            $payload['protected_until'] = $this->calculateProtectedUntil($createdAt);
        }

        return $payload;
    }
}
