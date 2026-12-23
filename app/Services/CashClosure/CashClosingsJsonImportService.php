<?php

declare(strict_types=1);

namespace App\Services\CashClosure;

use App\Models\CashClosing;
use App\Models\DailyCashClosure;
use App\Models\User;
use App\Services\Resources\ResourceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Servicio para previsualizar e importar cierres de caja históricos desde archivos JSON.
 */
class CashClosingsJsonImportService
{
    public function __construct(
        protected ResourceService $resourceService
    ) {}
    /**
     * Lista los usuarios disponibles como cajeros/vendedores y detecta al usuario por defecto (Richard).
     *
     * @return array{sellers: array<int, array<string, mixed>>, default_seller_id: int|null}
     */
    public function listSellers(?string $preferredSellerName = 'richard'): array
    {
        $users = User::query()
            ->select(['id', 'username', 'email', 'is_active'])
            ->orderBy('username')
            ->get();

        $defaultSellerId = null;
        $needle = mb_strtolower(trim((string) $preferredSellerName));

        $sellers = $users->map(function (User $user) use (&$defaultSellerId, $needle): array {
            $username = (string) ($user->username ?? '');
            $email = (string) ($user->email ?? '');

            if (
                $defaultSellerId === null
                && $needle !== ''
                && (
                    str_contains(mb_strtolower($username), $needle)
                    || str_contains(mb_strtolower($email), $needle)
                )
            ) {
                $defaultSellerId = (int) $user->id;
            }

            return [
                'id' => (int) $user->id,
                'username' => $username,
                'email' => $email,
                'label' => $email !== '' ? "{$username} ({$email})" : $username,
                'is_active' => (bool) ($user->is_active ?? true),
            ];
        })->values()->all();

        if ($defaultSellerId === null && !empty($sellers)) {
            $defaultSellerId = (int) $sellers[0]['id'];
        }

        return [
            'sellers' => $sellers,
            'default_seller_id' => $defaultSellerId,
        ];
    }

    /**
     * Analiza un archivo JSON de cierres de caja sin modificar la base de datos.
     *
     * @return array<string, mixed>
     */
    public function preview(string $fullPath, ?int $sellerId = null): array
    {
        $parsed = $this->parseJsonFile($fullPath);
        $rows = $parsed['rows'];
        $sellerName = (string) ($parsed['seller_name'] ?? 'richard');

        $sellersInfo = $this->listSellers($sellerName !== '' ? explode(' ', $sellerName)[0] : 'richard');
        $resolvedSellerId = $sellerId ?: $sellersInfo['default_seller_id'];

        $existingDays = $resolvedSellerId
            ? $this->getExistingClosingDays($resolvedSellerId)
            : [];

        $warnings = [];
        $duplicateCount = 0;
        $dates = [];
        $totals = [
            'total_usd' => 0.0,
            'total_cop' => 0.0,
            'total_bs' => 0.0,
            'cop_delivered' => 0.0,
            'usd_delivered' => 0.0,
        ];

        $sampleRows = [];
        foreach ($rows as $index => $row) {
            $day = $row['closing_day'];
            $dates[] = $day;
            $isDuplicate = isset($existingDays[$day]);
            if ($isDuplicate) {
                $duplicateCount++;
            }

            $totals['total_usd'] = round($totals['total_usd'] + $row['total_usd'], 2);
            $totals['total_cop'] = round($totals['total_cop'] + $row['total_cop'], 2);
            $totals['total_bs'] = round($totals['total_bs'] + $row['total_bs'], 2);
            $totals['cop_delivered'] = round($totals['cop_delivered'] + $row['cop_delivered'], 2);
            $totals['usd_delivered'] = round($totals['usd_delivered'] + $row['usd_delivered'], 2);

            if ($index < 10) {
                $sampleRows[] = [
                    'closing_date' => $row['closing_date'],
                    'source_closing_id' => $row['source_closing_id'],
                    'total_usd' => $row['total_usd'],
                    'total_cop' => $row['total_cop'],
                    'total_bs' => $row['total_bs'],
                    'cop_delivered' => $row['cop_delivered'],
                    'has_mismatch' => !empty($row['blind_mismatches']),
                    'is_duplicate' => $isDuplicate,
                ];
            }
        }

        if ($duplicateCount > 0) {
            $warnings[] = "Se detectaron {$duplicateCount} cierres cuya fecha ya existe para el vendedor seleccionado (se omitirán si la protección contra duplicados está activa).";
        }

        if ($resolvedSellerId === null) {
            $warnings[] = 'No se encontró un vendedor por defecto en la base de datos. Seleccione uno antes de importar.';
        }

        sort($dates);
        $rates = $this->loadExchangeRates();

        return [
            'summary' => [
                'source' => $parsed['source'],
                'seller_name' => $sellerName,
                'total_closings' => count($rows),
                'date_from' => $dates[0] ?? null,
                'date_to' => !empty($dates) ? $dates[count($dates) - 1] : null,
                'with_mismatches' => count(array_filter($rows, static fn (array $r): bool => !empty($r['blind_mismatches']))),
                'balanced' => count(array_filter($rows, static fn (array $r): bool => empty($r['blind_mismatches']))),
                'duplicates_in_db' => $duplicateCount,
                'exchange_rates' => $rates,
                'totals' => $totals,
            ],
            'warnings' => $warnings,
            'sample_rows' => $sampleRows,
            'sellers' => $sellersInfo['sellers'],
            'default_seller_id' => $resolvedSellerId,
        ];
    }

    /**
     * Ejecuta la importación de cierres de caja desde JSON (con soporte dry-run e idempotencia).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function execute(string $fullPath, array $options): array
    {
        $parsed = $this->parseJsonFile($fullPath);
        $rows = $parsed['rows'];
        $sellerId = (int) ($options['seller_id'] ?? 0);
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $skipDuplicates = array_key_exists('skip_duplicates', $options) ? (bool) $options['skip_duplicates'] : true;
        $consolidateDaily = array_key_exists('consolidate_daily', $options) ? (bool) $options['consolidate_daily'] : true;

        if ($sellerId <= 0) {
            throw new InvalidArgumentException('Debe seleccionar un vendedor válido para asignar los cierres de caja.');
        }

        $rates = $this->loadExchangeRates();
        $existingDays = $this->getExistingClosingDays($sellerId);

        $stats = [
            'total_in_file' => count($rows),
            'created' => 0,
            'updated' => 0,
            'skipped_duplicates' => 0,
            'daily_closures_created' => 0,
            'daily_closures_updated' => 0,
            'errors' => 0,
        ];
        $warnings = [];
        $touchedDays = [];

        $runImport = function () use (
            $rows,
            $sellerId,
            $dryRun,
            $skipDuplicates,
            $consolidateDaily,
            $rates,
            &$existingDays,
            &$stats,
            &$warnings,
            &$touchedDays
        ): void {
            foreach ($rows as $row) {
                $day = $row['closing_day'];
                $existsForDay = isset($existingDays[$day]);

                if ($existsForDay && $skipDuplicates) {
                    $stats['skipped_duplicates']++;
                    continue;
                }

                $closingPayload = $this->buildCashClosingAttributes($row, $sellerId, $rates);

                if ($existsForDay) {
                    // Actualizar el cierre existente para esa fecha y vendedor (sin duplicar)
                    if (!$dryRun) {
                        $existingClosing = CashClosing::query()
                            ->where('seller_id', $sellerId)
                            ->whereDate('closing_date', $day)
                            ->orderByDesc('id')
                            ->first();

                        if ($existingClosing) {
                            $existingClosing->update($closingPayload);
                        }
                    }

                    $touchedDays[$day] = $row['closing_date'];
                    $stats['updated']++;
                    continue;
                }

                if (!$dryRun) {
                    $closing = CashClosing::create($closingPayload);
                    // Respetar fecha histórica en timestamps de creación para reportes cronológicos
                    DB::table('cash_closing')
                        ->where('id', $closing->id)
                        ->update([
                            'created_at' => $row['closing_date'],
                            'updated_at' => $row['closing_date'],
                        ]);
                }

                $existingDays[$day] = true;
                $touchedDays[$day] = $row['closing_date'];
                $stats['created']++;
            }

            if ($consolidateDaily && !empty($touchedDays)) {
                foreach ($touchedDays as $day => $dayDatetime) {
                    if ($dryRun) {
                        $existsDaily = DailyCashClosure::query()
                            ->whereDate('created_at', $day)
                            ->exists();
                        if ($existsDaily) {
                            $stats['daily_closures_updated']++;
                        } else {
                            $stats['daily_closures_created']++;
                        }
                        continue;
                    }

                    $result = $this->consolidateDailyClosureForDate($day, $dayDatetime);
                    if ($result === 'created') {
                        $stats['daily_closures_created']++;
                    } elseif ($result === 'updated') {
                        $stats['daily_closures_updated']++;
                    }
                }
            }
        };

        if ($dryRun) {
            $runImport();
        } else {
            DB::transaction($runImport);
        }

        return [
            'dry_run' => $dryRun,
            'stats' => $stats,
            'warnings' => $warnings,
        ];
    }

    /**
     * Lee, decodifica y valida el esquema del archivo JSON de cierres.
     *
     * @return array{source: string, seller_name: string, rows: array<int, array<string, mixed>>}
     */
    private function parseJsonFile(string $fullPath): array
    {
        if (!is_file($fullPath)) {
            throw new InvalidArgumentException('No se pudo leer el archivo JSON subido.');
        }

        $raw = file_get_contents($fullPath);
        if ($raw === false || trim($raw) === '') {
            throw new InvalidArgumentException('El archivo JSON está vacío.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('El archivo no contiene un JSON válido.');
        }

        $items = $decoded['cash_closings'] ?? (array_is_list($decoded) ? $decoded : null);
        if (!is_array($items) || empty($items)) {
            throw new InvalidArgumentException('El archivo JSON no contiene registros en la clave "cash_closings".');
        }

        $normalized = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }

            $rawDate = (string) ($item['closing_date'] ?? '');
            if ($rawDate === '') {
                throw new InvalidArgumentException("El registro #{$idx} no tiene 'closing_date'.");
            }

            $parsedDate = Carbon::parse($rawDate);
            $closingDatetime = $parsedDate->format('Y-m-d H:i:s');
            $closingDay = $parsedDate->format('Y-m-d');

            $copCash = $this->toFloat($item['cop_cash'] ?? 0);
            $copCashClean = max(0.0, $copCash);
            $copTransfer = max(0.0, $this->toFloat($item['cop_transfer'] ?? 0));
            $copSpare = max(0.0, $this->toFloat($item['cop_spare'] ?? 0));
            $copCashPaymentCredit = max(0.0, $this->toFloat($item['cop_cash_payment_credit'] ?? 0));
            $copThirdPartyCash = max(0.0, $this->toFloat($item['cop_third_party_cash'] ?? 0));

            $declaredCop = max(0.0, $this->toFloat($item['declared_cop'] ?? $copCashClean));

            // Regla de negocio inmutable: cop_delivered solo suma efectivo COP recibido, nunca resta vueltos en COP
            $computedCopDelivered = round($copCashClean + $copCashPaymentCredit + $copSpare + $copThirdPartyCash, 2);
            $rawCopDelivered = $this->toFloat($item['cop_delivered'] ?? $computedCopDelivered);
            $copDelivered = round(max($copCashClean, $rawCopDelivered, $declaredCop), 2);

            $usdCash = max(0.0, $this->toFloat($item['usd_cash'] ?? 0));
            $usdCredit = max(0.0, $this->toFloat($item['usd_credit'] ?? 0));
            $usdTransfer = max(0.0, $this->toFloat($item['usd_transfer'] ?? 0));
            $usdPaypal = max(0.0, $this->toFloat($item['usd_paypal'] ?? 0));
            $usdBinance = max(0.0, $this->toFloat($item['usd_binance'] ?? 0));
            $usdDelivered = max(0.0, $this->toFloat($item['usd_delivered'] ?? $usdCash));

            $bsCash = max(0.0, $this->toFloat($item['bs_cash'] ?? 0));
            $bsCardDebito = max(0.0, $this->toFloat($item['bs_card_debito'] ?? 0));
            $bsCardCredit = max(0.0, $this->toFloat($item['bs_card_credit'] ?? 0));
            $bsTransfer = max(0.0, $this->toFloat($item['bs_transfer'] ?? 0));
            $bsMobile = max(0.0, $this->toFloat($item['bs_mobile'] ?? 0));
            $bsBiopago = max(0.0, $this->toFloat($item['bs_biopago'] ?? 0));
            $bsDelivered = max(0.0, $this->toFloat($item['bs_delivered'] ?? $bsCash));

            $totalBs = round($bsCash + $bsCardDebito + $bsCardCredit + $bsTransfer + $bsMobile + $bsBiopago, 2);
            $totalUsd = round($usdCash + $usdCredit + $usdTransfer + $usdPaypal + $usdBinance, 2);
            $totalCop = round($copCashClean + $copTransfer + max(0.0, round($declaredCop - $copCashClean, 2)), 2);

            $mismatches = $item['blind_mismatches'] ?? [];
            if (is_string($mismatches)) {
                $decodedMm = json_decode($mismatches, true);
                $mismatches = is_array($decodedMm) ? $decodedMm : [];
            }

            $normalized[] = [
                'source_closing_id' => isset($item['source_closing_id']) ? (int) $item['source_closing_id'] : null,
                'closing_date' => $closingDatetime,
                'closing_day' => $closingDay,
                'status' => CashClosing::CLOSED,
                'total_sales' => max(0.0, $this->toFloat($item['total_sales'] ?? 0)),
                'total_usd' => $totalUsd,
                'total_cop' => $totalCop,
                'total_bs' => $totalBs,
                'bs_card_debito' => $bsCardDebito,
                'bs_card_credit' => $bsCardCredit,
                'bs_cash' => $bsCash,
                'bs_transfer' => $bsTransfer,
                'bs_mobile' => $bsMobile,
                'bs_biopago' => $bsBiopago,
                'cop_cash' => $copCashClean,
                'cop_transfer' => $copTransfer,
                'cop_conversion' => max(0.0, $this->toFloat($item['cop_conversion'] ?? 0)),
                'cop_spare' => $copSpare,
                'usd_transfer' => $usdTransfer,
                'usd_cash' => $usdCash,
                'usd_paypal' => $usdPaypal,
                'usd_binance' => $usdBinance,
                'usd_conversion' => max(0.0, $this->toFloat($item['usd_conversion'] ?? 0)),
                'usd_credit' => $usdCredit,
                'usd_cashea_credit' => max(0.0, $this->toFloat($item['usd_cashea_credit'] ?? 0)),
                'usd_balance' => $this->toFloat($item['usd_balance'] ?? 0),
                'usd_delivered' => $usdDelivered,
                'usd_third_party_cash' => max(0.0, $this->toFloat($item['usd_third_party_cash'] ?? 0)),
                'cop_delivered' => $copDelivered,
                'cop_third_party_cash' => $copThirdPartyCash,
                'bs_delivered' => $bsDelivered,
                'bs_third_party_cash' => max(0.0, $this->toFloat($item['bs_third_party_cash'] ?? 0)),
                'bs_card_payment_credit' => max(0.0, $this->toFloat($item['bs_card_payment_credit'] ?? 0)),
                'bs_cash_payment_credit' => max(0.0, $this->toFloat($item['bs_cash_payment_credit'] ?? 0)),
                'bs_transfer_payment_credit' => max(0.0, $this->toFloat($item['bs_transfer_payment_credit'] ?? 0)),
                'bs_mobile_payment_credit' => max(0.0, $this->toFloat($item['bs_mobile_payment_credit'] ?? 0)),
                'bs_biopago_payment_credit' => max(0.0, $this->toFloat($item['bs_biopago_payment_credit'] ?? 0)),
                'cop_cash_payment_credit' => $copCashPaymentCredit,
                'cop_transfer_payment_credit' => max(0.0, $this->toFloat($item['cop_transfer_payment_credit'] ?? 0)),
                'cop_conversion_payment_credit' => max(0.0, $this->toFloat($item['cop_conversion_payment_credit'] ?? 0)),
                'usd_transfer_payment_credit' => max(0.0, $this->toFloat($item['usd_transfer_payment_credit'] ?? 0)),
                'usd_cash_payment_credit' => max(0.0, $this->toFloat($item['usd_cash_payment_credit'] ?? 0)),
                'usd_paypal_payment_credit' => max(0.0, $this->toFloat($item['usd_paypal_payment_credit'] ?? 0)),
                'usd_binance_payment_credit' => max(0.0, $this->toFloat($item['usd_binance_payment_credit'] ?? 0)),
                'declared_cop' => $declaredCop,
                'declared_cop_transfer' => max(0.0, $this->toFloat($item['declared_cop_transfer'] ?? $copTransfer)),
                'declared_usd' => max(0.0, $this->toFloat($item['declared_usd'] ?? $usdCash)),
                'declared_credit' => max(0.0, $this->toFloat($item['declared_credit'] ?? $usdCredit)),
                'declared_bs_mobile' => max(0.0, $this->toFloat($item['declared_bs_mobile'] ?? $bsMobile)),
                'declared_bs_card' => max(0.0, $this->toFloat($item['declared_bs_card'] ?? $bsCardDebito)),
                'blind_mismatches' => array_values($mismatches),
                'blind_note' => (string) ($item['blind_note'] ?? ''),
                'diff_cop' => $this->toFloat($item['diff_cop'] ?? 0),
                'diff_cop_transfer' => $this->toFloat($item['diff_cop_transfer'] ?? 0),
                'diff_usd' => $this->toFloat($item['diff_usd'] ?? 0),
                'diff_credit' => $this->toFloat($item['diff_credit'] ?? 0),
                'diff_bs_mobile' => $this->toFloat($item['diff_bs_mobile'] ?? 0),
                'diff_bs_card' => $this->toFloat($item['diff_bs_card'] ?? 0),
            ];
        }

        return [
            'source' => (string) ($decoded['source'] ?? 'json_import'),
            'seller_name' => (string) ($decoded['seller_name'] ?? ''),
            'rows' => $normalized,
        ];
    }

    /**
     * Construye el arreglo listo para persistir en la tabla cash_closing.
     *
     * @param array<string, mixed> $row
     * @param array{bs: float, cop: float} $rates
     * @return array<string, mixed>
     */
    private function buildCashClosingAttributes(array $row, int $sellerId, array $rates): array
    {
        $totalSales = (float) $row['total_sales'];
        if ($totalSales <= 0.0) {
            $copInUsd = $rates['cop'] > 0 ? ($row['total_cop'] / $rates['cop']) : 0.0;
            $bsInUsd = $rates['bs'] > 0 ? ($row['total_bs'] / $rates['bs']) : 0.0;
            $totalSales = round($row['total_usd'] + $copInUsd + $bsInUsd, 2);
        }

        return [
            'seller_id' => $sellerId,
            'closing_date' => $row['closing_date'],
            'status' => CashClosing::CLOSED,
            'total_sales' => $totalSales,
            'total_usd' => $row['total_usd'],
            'total_cop' => $row['total_cop'],
            'total_bs' => $row['total_bs'],
            'bs_card_debito' => $row['bs_card_debito'],
            'bs_card_credit' => $row['bs_card_credit'],
            'bs_cash' => $row['bs_cash'],
            'bs_transfer' => $row['bs_transfer'],
            'bs_mobile' => $row['bs_mobile'],
            'bs_biopago' => $row['bs_biopago'],
            'cop_cash' => $row['cop_cash'],
            'cop_transfer' => $row['cop_transfer'],
            'cop_conversion' => $row['cop_conversion'],
            'cop_spare' => $row['cop_spare'],
            'usd_transfer' => $row['usd_transfer'],
            'usd_cash' => $row['usd_cash'],
            'usd_paypal' => $row['usd_paypal'],
            'usd_binance' => $row['usd_binance'],
            'usd_conversion' => $row['usd_conversion'],
            'usd_credit' => $row['usd_credit'],
            'usd_cashea_credit' => $row['usd_cashea_credit'],
            'usd_balance' => $row['usd_balance'],
            'usd_delivered' => $row['usd_delivered'],
            'usd_third_party_cash' => $row['usd_third_party_cash'],
            'cop_delivered' => $row['cop_delivered'],
            'cop_third_party_cash' => $row['cop_third_party_cash'],
            'bs_delivered' => $row['bs_delivered'],
            'bs_third_party_cash' => $row['bs_third_party_cash'],
            'bs_card_payment_credit' => $row['bs_card_payment_credit'],
            'bs_cash_payment_credit' => $row['bs_cash_payment_credit'],
            'bs_transfer_payment_credit' => $row['bs_transfer_payment_credit'],
            'bs_mobile_payment_credit' => $row['bs_mobile_payment_credit'],
            'bs_biopago_payment_credit' => $row['bs_biopago_payment_credit'],
            'cop_cash_payment_credit' => $row['cop_cash_payment_credit'],
            'cop_transfer_payment_credit' => $row['cop_transfer_payment_credit'],
            'cop_conversion_payment_credit' => $row['cop_conversion_payment_credit'],
            'usd_transfer_payment_credit' => $row['usd_transfer_payment_credit'],
            'usd_cash_payment_credit' => $row['usd_cash_payment_credit'],
            'usd_paypal_payment_credit' => $row['usd_paypal_payment_credit'],
            'usd_binance_payment_credit' => $row['usd_binance_payment_credit'],
            'declared_cop' => $row['declared_cop'],
            'declared_cop_transfer' => $row['declared_cop_transfer'],
            'declared_usd' => $row['declared_usd'],
            'declared_credit' => $row['declared_credit'],
            'declared_bs_mobile' => $row['declared_bs_mobile'],
            'declared_bs_card' => $row['declared_bs_card'],
            'blind_mismatches' => json_encode($row['blind_mismatches']),
            'blind_note' => $row['blind_note'],
            'diff_cop' => $row['diff_cop'],
            'diff_cop_transfer' => $row['diff_cop_transfer'],
            'diff_usd' => $row['diff_usd'],
            'diff_credit' => $row['diff_credit'],
            'diff_bs_mobile' => $row['diff_bs_mobile'],
            'diff_bs_card' => $row['diff_bs_card'],
        ];
    }

    /**
     * Crea o actualiza el cierre diario consolidado (daily_closures) para una fecha dada.
     */
    private function consolidateDailyClosureForDate(string $day, string $dayDatetime): ?string
    {
        $cashClosings = CashClosing::query()
            ->whereDate('closing_date', $day)
            ->where('status', CashClosing::CLOSED)
            ->get();

        if ($cashClosings->isEmpty()) {
            return null;
        }

        $dailyHelper = new DailyCashClosure();
        $totalCopPaymentInUsd = $dailyHelper->getTotalCopPaymentInUsd($cashClosings);
        $totalBsPaymentInUsd = $dailyHelper->getTotalBsPaymentInUsd($cashClosings);
        $totalCopDeliveryInUsd = $dailyHelper->getTotalCopDeliveryInUsd($cashClosings);
        $totalBsDeliveryInUsd = $dailyHelper->getTotalBsDeliveryInUsd($cashClosings);

        $dailyClosureBsSum = (float) $cashClosings->sum('bs_cash')
            + (float) $cashClosings->sum('bs_card_debito')
            + (float) $cashClosings->sum('bs_card_credit')
            + (float) $cashClosings->sum('bs_transfer')
            + (float) $cashClosings->sum('bs_mobile')
            + (float) $cashClosings->sum('bs_biopago');

        $attributes = [
            'total_sales' => round((float) $cashClosings->sum('total_sales'), 2),
            'total_usd' => round((float) $cashClosings->sum('total_usd'), 2),
            'total_cop' => round((float) $cashClosings->sum('total_cop'), 2),
            'total_bs' => round($dailyClosureBsSum > 0 ? $dailyClosureBsSum : (float) $cashClosings->sum('total_bs'), 2),
            'bs_card' => round((float) $cashClosings->sum('bs_card_debito') + (float) $cashClosings->sum('bs_card_credit'), 2),
            'bs_cash' => round((float) $cashClosings->sum('bs_cash'), 2),
            'bs_card_debito' => round((float) $cashClosings->sum('bs_card_debito'), 2),
            'bs_card_credit' => round((float) $cashClosings->sum('bs_card_credit'), 2),
            'bs_transfer' => round((float) $cashClosings->sum('bs_transfer'), 2),
            'bs_mobile' => round((float) $cashClosings->sum('bs_mobile'), 2),
            'bs_biopago' => round((float) $cashClosings->sum('bs_biopago'), 2),
            'usd_cash' => round((float) $cashClosings->sum('usd_cash'), 2),
            'usd_transfer' => round((float) $cashClosings->sum('usd_transfer'), 2),
            'usd_paypal' => round((float) $cashClosings->sum('usd_paypal'), 2),
            'usd_binance' => round((float) $cashClosings->sum('usd_binance'), 2),
            'cop_cash' => round((float) $cashClosings->sum('cop_cash'), 2),
            'cop_transfer' => round((float) $cashClosings->sum('cop_transfer'), 2),
            'cop_spare' => round((float) $cashClosings->sum('cop_spare'), 2),
            'usd_delivered' => round((float) $cashClosings->sum('usd_delivered'), 2),
            'usd_third_party_cash' => round((float) $cashClosings->sum('usd_third_party_cash'), 2),
            'cop_delivered' => round((float) $cashClosings->sum('cop_delivered'), 2),
            'cop_third_party_cash' => round((float) $cashClosings->sum('cop_third_party_cash'), 2),
            'bs_delivered' => round((float) $cashClosings->sum('bs_delivered'), 2),
            'bs_third_party_cash' => round((float) $cashClosings->sum('bs_third_party_cash'), 2),
            'total_credits' => round((float) $cashClosings->sum('usd_credit'), 2),
            'total_payment_credit' => round(
                (float) $cashClosings->sum('usd_transfer_payment_credit')
                + (float) $cashClosings->sum('usd_cash_payment_credit')
                + (float) $cashClosings->sum('usd_paypal_payment_credit')
                + (float) $cashClosings->sum('usd_binance_payment_credit')
                + $totalCopPaymentInUsd
                + $totalBsPaymentInUsd,
                2
            ),
            'total_delivery' => round(
                $totalCopDeliveryInUsd
                + (float) $cashClosings->sum('usd_delivered')
                + (float) $cashClosings->sum('usd_transfer')
                + (float) $cashClosings->sum('usd_paypal')
                + (float) $cashClosings->sum('usd_binance')
                + $totalBsDeliveryInUsd,
                2
            ),
        ];

        $existingDaily = DailyCashClosure::query()
            ->whereDate('created_at', $day)
            ->first();

        if ($existingDaily) {
            $existingDaily->update($attributes);
            $dailyId = $existingDaily->id;
            $status = 'updated';
        } else {
            $daily = DailyCashClosure::create(array_merge($attributes, [
                'created_at' => $dayDatetime,
                'updated_at' => $dayDatetime,
            ]));
            $dailyId = $daily->id;
            $status = 'created';
        }

        CashClosing::query()
            ->whereIn('id', $cashClosings->pluck('id')->all())
            ->whereNull('daily_closure_id')
            ->update(['daily_closure_id' => $dailyId]);

        return $status;
    }

    /**
     * Obtiene el mapa de fechas (YYYY-MM-DD) que ya tienen cierre registrado para el vendedor.
     *
     * @return array<string, bool>
     */
    private function getExistingClosingDays(int $sellerId): array
    {
        $dates = CashClosing::query()
            ->select(['closing_date'])
            ->where('seller_id', $sellerId)
            ->whereNotNull('closing_date')
            ->pluck('closing_date');

        $days = [];
        foreach ($dates as $dt) {
            $days[Carbon::parse((string) $dt)->format('Y-m-d')] = true;
        }

        return $days;
    }

    /**
     * Obtiene las tasas activas BS y COP usando ResourceService (soporta COP/COPC y tasa TPV de Bs).
     *
     * @return array{bs: float, cop: float}
     */
    private function loadExchangeRates(): array
    {
        $bs = (float) $this->resourceService->getExchangeRate('BS');
        $cop = (float) $this->resourceService->getExchangeRate('COP');

        // Protección ante tasas COP corruptas o faltantes (nunca dividir COP entre 1.0)
        if ($cop < 100.0) {
            $cop = 3300.0;
        }

        if ($bs <= 0.0) {
            $bs = 1.0;
        }

        return [
            'bs' => round($bs, 4),
            'cop' => round($cop, 4),
        ];
    }

    private function toFloat(mixed $value): float
    {
        return round((float) $value, 2);
    }
}
