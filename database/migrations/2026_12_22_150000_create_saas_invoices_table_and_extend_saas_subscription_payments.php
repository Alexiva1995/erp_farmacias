<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla saas_invoices y vincular de forma retrocompatible saas_subscription_payments.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_invoices')) {
            Schema::create('saas_invoices', function (Blueprint $table) {
                $table->id();
                $table->string('invoice_number', 50)->unique();
                $table->string('tenant_id', 100)->index();
                $table->unsignedBigInteger('saas_subscription_id')->nullable()->index();
                $table->unsignedBigInteger('seller_id')->nullable()->index();
                $table->string('seller_name', 120)->nullable();
                $table->date('period_start')->nullable();
                $table->date('period_end')->nullable();
                $table->date('due_date')->index();
                $table->decimal('subtotal_usd', 12, 2)->default(0.00);
                $table->decimal('discount_usd', 12, 2)->default(0.00);
                $table->decimal('total_usd', 12, 2)->default(0.00);
                $table->decimal('paid_usd', 12, 2)->default(0.00);
                $table->decimal('balance_usd', 12, 2)->default(0.00);
                $table->string('status', 30)->default('pending')->index();
                $table->text('notes')->nullable();
                $table->text('void_reason')->nullable();
                $table->timestamp('voided_at')->nullable();
                $table->unsignedBigInteger('issued_by')->nullable();
                $table->unsignedBigInteger('voided_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });

            if (DB::getDriverName() !== 'sqlite') {
                Schema::table('saas_invoices', function (Blueprint $table) {
                    if (Schema::hasTable('saas_subscriptions')) {
                        $table->foreign('saas_subscription_id')
                            ->references('id')
                            ->on('saas_subscriptions')
                            ->nullOnDelete();
                    }

                    if (Schema::hasTable('saas_sellers')) {
                        $table->foreign('seller_id')
                            ->references('id')
                            ->on('saas_sellers')
                            ->nullOnDelete();
                    }
                });
            }
        }

        if (Schema::hasTable('saas_subscription_payments')) {
            Schema::table('saas_subscription_payments', function (Blueprint $table) {
                if (!Schema::hasColumn('saas_subscription_payments', 'saas_invoice_id')) {
                    $table->unsignedBigInteger('saas_invoice_id')->nullable()->index();
                }

                if (!Schema::hasColumn('saas_subscription_payments', 'proof_path')) {
                    $table->string('proof_path', 255)->nullable();
                }

                if (!Schema::hasColumn('saas_subscription_payments', 'exchange_rate')) {
                    $table->decimal('exchange_rate', 14, 4)->default(1.0000);
                }
            });

            if (
                DB::getDriverName() !== 'sqlite'
                && Schema::hasTable('saas_invoices')
                && Schema::hasColumn('saas_subscription_payments', 'saas_invoice_id')
            ) {
                Schema::table('saas_subscription_payments', function (Blueprint $table) {
                    $table->foreign('saas_invoice_id')
                        ->references('id')
                        ->on('saas_invoices')
                        ->nullOnDelete();
                });
            }
        }
    }

    /**
     * Revertir cambios en saas_subscription_payments y eliminar saas_invoices.
     */
    public function down(): void
    {
        if (Schema::hasTable('saas_subscription_payments')) {
            if (DB::getDriverName() !== 'sqlite' && Schema::hasColumn('saas_subscription_payments', 'saas_invoice_id')) {
                Schema::table('saas_subscription_payments', function (Blueprint $table) {
                    $table->dropForeign(['saas_invoice_id']);
                });
            }

            Schema::table('saas_subscription_payments', function (Blueprint $table) {
                if (Schema::hasColumn('saas_subscription_payments', 'saas_invoice_id')) {
                    $table->dropIndex(['saas_invoice_id']);
                    $table->dropColumn('saas_invoice_id');
                }

                if (Schema::hasColumn('saas_subscription_payments', 'proof_path')) {
                    $table->dropColumn('proof_path');
                }
            });
        }

        Schema::dropIfExists('saas_invoices');
    }
};
