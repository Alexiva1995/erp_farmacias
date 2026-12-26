<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\SaasSellerPayout;
use App\Models\SaasSubscriptionPayment;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionCurrency;
use App\TransactionMovementType;
use App\TransactionType;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SaasAccountingBridgeService
{
    public const INCOME_CATEGORY_NAME = 'Ingresos SaaS / Licencias';
    public const SELLER_EXPENSE_CATEGORY_NAME = 'Comisiones Vendedores SaaS';

    /**
     * Sincroniza (crea, actualiza o revierte) el ingreso en transactions para un pago SaaS.
     */
    public function syncPaymentIncome(SaasSubscriptionPayment $payment, ?int $userId = null): ?Transaction
    {
        try {
            if ((string) $payment->status !== 'approved') {
                $this->removePaymentIncome($payment);
                return null;
            }

            $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
            $schema = Schema::connection($centralConn);
            if (!$schema->hasTable('transactions') || !$schema->hasTable('expense_categories')) {
                return null;
            }

            $resolvedUserId = $userId
                ?? ($payment->approved_by ? (int) $payment->approved_by : null)
                ?? User::on($centralConn)->value('id');

            if (!$resolvedUserId) {
                Log::warning("[SaasAccountingBridge] Sin usuario para registrar ingreso del pago SaaS #{$payment->id}.");
                return null;
            }

            $category = ExpenseCategory::on($centralConn)->firstOrCreate([
                'name' => self::INCOME_CATEGORY_NAME,
            ]);

            [$currency, $amount, $exchangeRate] = $this->resolveCurrencyAndAmount($payment);
            $type = $this->mapPaymentMethodToTransactionType((string) $payment->payment_method);

            $payment->loadMissing(['subscription:id,company_name,tenant_id', 'invoice:id,invoice_number']);
            $company = $payment->subscription?->company_name ?: $payment->tenant_id;
            $invoiceTag = $payment->invoice?->invoice_number ? " ({$payment->invoice->invoice_number})" : '';
            $cycleTag = match ((string) ($payment->payment_cycle_type ?? '')) {
                'first_month' => ' [1.er mes]',
                'recurring' => ' [Recurrente]',
                default => '',
            };
            $description = "Pago SaaS {$payment->receipt_number} - {$company}{$invoiceTag}{$cycleTag}";
            if (mb_strlen($description) > 250) {
                $description = mb_substr($description, 0, 247) . '...';
            }

            $transactionDate = $payment->paid_at
                ? Carbon::parse($payment->paid_at)->format('Y-m-d')
                : now()->format('Y-m-d');

            $payload = [
                'user_id' => (int) $resolvedUserId,
                'category_id' => (int) $category->id,
                'exchange_rate' => $exchangeRate,
                'description' => $description,
                'currency' => $currency->value,
                'type' => $type->value,
                'amount' => $amount,
                'movement_type' => TransactionMovementType::IN->value,
                'transaction_date' => $transactionDate,
            ];

            $transaction = null;
            if ($payment->transaction_id) {
                $transaction = Transaction::on($centralConn)->find((int) $payment->transaction_id);
            }

            if ($transaction) {
                $transaction->update($payload);
            } else {
                $transaction = Transaction::on($centralConn)->create($payload);
                if ($schema->hasColumn('saas_subscription_payments', 'transaction_id')) {
                    $payment->updateQuietly(['transaction_id' => (int) $transaction->id]);
                }
            }

            return $transaction;
        } catch (\Throwable $e) {
            Log::warning("[SaasAccountingBridge] Error sincronizando ingreso para pago SaaS #{$payment->id}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Elimina el ingreso en transactions vinculado a un pago SaaS si existe.
     */
    public function removePaymentIncome(SaasSubscriptionPayment $payment): void
    {
        try {
            $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
            $schema = Schema::connection($centralConn);
            if (!$schema->hasTable('transactions')) {
                return;
            }

            $transactionId = $payment->transaction_id ? (int) $payment->transaction_id : null;
            if (!$transactionId) {
                return;
            }

            Transaction::on($centralConn)->where('id', $transactionId)->delete();

            if ($schema->hasColumn('saas_subscription_payments', 'transaction_id') && $payment->exists) {
                $payment->updateQuietly(['transaction_id' => null]);
            }
        } catch (\Throwable $e) {
            Log::warning("[SaasAccountingBridge] Error revirtiendo ingreso del pago SaaS #{$payment->id}: " . $e->getMessage());
        }
    }

    /**
     * Resuelve moneda soportada, monto y tasa para transactions.
     *
     * @return array{0: TransactionCurrency, 1: float, 2: float}
     */
    protected function resolveCurrencyAndAmount(SaasSubscriptionPayment $payment): array
    {
        $rawCurrency = strtoupper(trim((string) ($payment->currency ?: 'USD')));
        $currency = TransactionCurrency::tryFrom($rawCurrency);

        if ($currency !== null) {
            $rate = (float) ($payment->exchange_rate ?: 1.0);
            $amount = $currency === TransactionCurrency::USD
                ? (float) $payment->amount_usd
                : (float) ($payment->amount_paid_currency ?: round((float) $payment->amount_usd * $rate, 2));

            return [$currency, round(max(0.0, $amount), 2), $rate > 0 ? $rate : 1.0];
        }

        // Monedas fuera del enum (ej. EUR) se registran por su equivalente en USD
        return [TransactionCurrency::USD, round(max(0.0, (float) $payment->amount_usd), 2), 1.0];
    }

    /**
     * Crea el gasto en expenses y el egreso en transactions al liquidar comisiones a un vendedor.
     *
     * @return array{expense_id: int|null, transaction_id: int|null}
     */
    public function createSellerPayoutAccounting(SaasSellerPayout $payout, ?int $userId = null): array
    {
        $expenseId = null;
        $transactionId = null;

        try {
            $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
            $schema = Schema::connection($centralConn);
            if (!$schema->hasTable('expense_categories')) {
                return ['expense_id' => null, 'transaction_id' => null];
            }

            $resolvedUserId = $userId
                ?? ($payout->paid_by ? (int) $payout->paid_by : null)
                ?? User::on($centralConn)->value('id');

            if (!$resolvedUserId) {
                Log::warning("[SaasAccountingBridge] Sin usuario para registrar gasto de liquidación #{$payout->id}.");
                return ['expense_id' => null, 'transaction_id' => null];
            }

            $category = ExpenseCategory::on($centralConn)->firstOrCreate([
                'name' => self::SELLER_EXPENSE_CATEGORY_NAME,
            ]);

            $payout->loadMissing('seller:id,name,code');
            $sellerLabel = $payout->seller
                ? "{$payout->seller->name} ({$payout->seller->code})"
                : "Vendedor #{$payout->seller_id}";
            $periodLabel = ($payout->period_from?->format('d/m/Y') ?? '—')
                . ' - ' . ($payout->period_to?->format('d/m/Y') ?? '—');
            $description = "Comisión SaaS - {$sellerLabel} [{$periodLabel}]";
            if ($payout->reference_number) {
                $description .= " Ref: {$payout->reference_number}";
            }
            if (mb_strlen($description) > 250) {
                $description = mb_substr($description, 0, 247) . '...';
            }

            $expenseDate = $payout->paid_at
                ? Carbon::parse($payout->paid_at)->format('Y-m-d')
                : now()->format('Y-m-d');
            $amountUsd = round(max(0.0, (float) $payout->total_usd), 2);
            $expenseCount = $this->mapPaymentMethodToExpenseCount((string) $payout->payment_method);

            if ($schema->hasTable('expenses')) {
                $expense = Expense::on($centralConn)->create([
                    'name' => $description,
                    'category_id' => (int) $category->id,
                    'amount' => $amountUsd,
                    'currency' => 'USD',
                    'has_invoice' => false,
                    'is_deductible' => true,
                    'expense_date' => $expenseDate,
                    'user_id' => (int) $resolvedUserId,
                    'status' => Expense::STATUS_APPROVED,
                    'count' => $expenseCount,
                    'conversion_rate' => 1,
                    'exchange_rate' => 1,
                    'total_usd' => $amountUsd,
                    'approved_by_id' => (int) $resolvedUserId,
                    'approved_at' => now(),
                    'status_note' => 'Generado automáticamente desde liquidación de vendedor SaaS.',
                ]);
                $expenseId = (int) $expense->id;
            }

            if ($schema->hasTable('transactions')) {
                $txType = $this->mapPaymentMethodToTransactionType((string) $payout->payment_method);
                $transaction = Transaction::on($centralConn)->create([
                    'user_id' => (int) $resolvedUserId,
                    'category_id' => (int) $category->id,
                    'exchange_rate' => 1.0,
                    'description' => $description,
                    'currency' => TransactionCurrency::USD->value,
                    'type' => $txType->value,
                    'amount' => $amountUsd,
                    'movement_type' => TransactionMovementType::OUT->value,
                    'transaction_date' => $expenseDate,
                ]);
                $transactionId = (int) $transaction->id;
            }

            $payout->updateQuietly([
                'expense_id' => $expenseId,
                'transaction_id' => $transactionId,
            ]);
        } catch (\Throwable $e) {
            Log::warning("[SaasAccountingBridge] Error registrando gasto para liquidación #{$payout->id}: " . $e->getMessage());
        }

        return ['expense_id' => $expenseId, 'transaction_id' => $transactionId];
    }

    /**
     * Revierte el gasto y el egreso vinculados a una liquidación de vendedor SaaS.
     */
    public function removeSellerPayoutAccounting(SaasSellerPayout $payout): void
    {
        try {
            $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
            $schema = Schema::connection($centralConn);

            if ($payout->expense_id && $schema->hasTable('expenses')) {
                Expense::on($centralConn)->where('id', (int) $payout->expense_id)->delete();
            }

            if ($payout->transaction_id && $schema->hasTable('transactions')) {
                Transaction::on($centralConn)->where('id', (int) $payout->transaction_id)->delete();
            }
        } catch (\Throwable $e) {
            Log::warning("[SaasAccountingBridge] Error revirtiendo gasto/egreso de liquidación #{$payout->id}: " . $e->getMessage());
        }
    }

    /**
     * Mapea el método de pago SaaS a la etiqueta esperada en expenses.count.
     */
    protected function mapPaymentMethodToExpenseCount(string $method): string
    {
        return match (strtolower(trim($method))) {
            'cash', 'cash_usd', 'efectivo' => Expense::COUNT_EFECTIVO,
            'binance', 'usdt', 'crypto' => Expense::COUNT_BINANCE,
            'paypal' => Expense::COUNT_PAYPAL,
            'pago_movil', 'pagomovil', 'mobile' => Expense::COUNT_PAGO_MOVIL,
            'card', 'credit_card', 'tarjeta' => Expense::COUNT_TARJETA,
            default => Expense::COUNT_TRANSFERENCIA,
        };
    }

    /**
     * Mapea el método de pago SaaS al enum TransactionType.
     */
    protected function mapPaymentMethodToTransactionType(string $method): TransactionType
    {
        return match (strtolower(trim($method))) {
            'cash', 'cash_usd', 'efectivo' => TransactionType::CASH,
            'binance', 'usdt', 'crypto' => TransactionType::BINANCE,
            'paypal' => TransactionType::PAYPAL,
            'pago_movil', 'pagomovil', 'mobile' => TransactionType::MOBILE,
            'card', 'credit_card', 'tarjeta' => TransactionType::CARD,
            default => TransactionType::TRANSFER,
        };
    }
}
