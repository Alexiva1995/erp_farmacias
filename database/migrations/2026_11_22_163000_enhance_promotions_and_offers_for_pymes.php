<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecuta las mejoras de promociones para farmacias y restaurantes PyME.
     */
    public function up(): void
    {
        if (Schema::hasTable('general_promotions')) {
            Schema::table('general_promotions', function (Blueprint $table) {
                if (!Schema::hasColumn('general_promotions', 'name')) {
                    $table->string('name', 120)->nullable()->after('id');
                }
                if (!Schema::hasColumn('general_promotions', 'discount_percentage')) {
                    $table->decimal('discount_percentage', 5, 2)->nullable()->after('fixed_price');
                }
                if (!Schema::hasColumn('general_promotions', 'start_date')) {
                    $table->date('start_date')->nullable()->after('categories');
                }
                if (!Schema::hasColumn('general_promotions', 'end_date')) {
                    $table->date('end_date')->nullable()->after('start_date');
                }
                if (!Schema::hasColumn('general_promotions', 'days_of_week')) {
                    $table->json('days_of_week')->nullable()->after('end_date');
                }
                if (!Schema::hasColumn('general_promotions', 'start_time')) {
                    $table->time('start_time')->nullable()->after('days_of_week');
                }
                if (!Schema::hasColumn('general_promotions', 'end_time')) {
                    $table->time('end_time')->nullable()->after('start_time');
                }
                if (!Schema::hasColumn('general_promotions', 'min_order_amount')) {
                    $table->decimal('min_order_amount', 10, 2)->nullable()->after('end_time');
                }
                if (!Schema::hasColumn('general_promotions', 'coupon_code')) {
                    $table->string('coupon_code', 50)->nullable()->after('min_order_amount');
                }
                if (!Schema::hasColumn('general_promotions', 'sales_channel')) {
                    $table->string('sales_channel', 20)->default('all')->after('coupon_code');
                }
                if (!Schema::hasColumn('general_promotions', 'stackable')) {
                    $table->boolean('stackable')->default(false)->after('sales_channel');
                }
                if (!Schema::hasColumn('general_promotions', 'priority')) {
                    $table->integer('priority')->default(10)->after('stackable');
                }
            });

            try {
                Schema::table('general_promotions', function (Blueprint $table) {
                    $table->index('coupon_code', 'idx_general_promotions_coupon');
                });
            } catch (\Throwable) {
            }
            try {
                Schema::table('general_promotions', function (Blueprint $table) {
                    $table->index(['is_active', 'start_date', 'end_date'], 'idx_general_promotions_active_dates');
                });
            } catch (\Throwable) {
            }
        }

        if (Schema::hasTable('individual_offers')) {
            if (DB::getDriverName() !== 'sqlite') {
                try {
                    Schema::table('individual_offers', function (Blueprint $table) {
                        $table->dropForeign(['product_id']);
                    });
                } catch (\Throwable) {
                }
            }

            Schema::table('individual_offers', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable()->change();
                if (!Schema::hasColumn('individual_offers', 'dish_id')) {
                    $table->unsignedBigInteger('dish_id')->nullable()->after('product_id');
                }
                if (!Schema::hasColumn('individual_offers', 'is_active')) {
                    $table->boolean('is_active')->default(true)->after('one_per_customer');
                }
                if (!Schema::hasColumn('individual_offers', 'days_of_week')) {
                    $table->json('days_of_week')->nullable()->after('end_date');
                }
                if (!Schema::hasColumn('individual_offers', 'start_time')) {
                    $table->time('start_time')->nullable()->after('days_of_week');
                }
                if (!Schema::hasColumn('individual_offers', 'end_time')) {
                    $table->time('end_time')->nullable()->after('start_time');
                }
            });

            try {
                Schema::table('individual_offers', function (Blueprint $table) {
                    $table->index('dish_id', 'idx_individual_offer_dish');
                });
            } catch (\Throwable) {
            }

            if (DB::getDriverName() !== 'sqlite') {
                try {
                    Schema::table('individual_offers', function (Blueprint $table) {
                        $table->foreign('product_id')->references('id')->on('products')->onDelete('cascade');
                    });
                } catch (\Throwable) {
                }
                if (Schema::hasTable('dishes')) {
                    try {
                        Schema::table('individual_offers', function (Blueprint $table) {
                            $table->foreign('dish_id')->references('id')->on('dishes')->onDelete('cascade');
                        });
                    } catch (\Throwable) {
                    }
                }
            }
        }

        if (Schema::hasTable('category_offers')) {
            Schema::table('category_offers', function (Blueprint $table) {
                if (!Schema::hasColumn('category_offers', 'days_of_week')) {
                    $table->json('days_of_week')->nullable()->after('end_date');
                }
                if (!Schema::hasColumn('category_offers', 'start_time')) {
                    $table->time('start_time')->nullable()->after('days_of_week');
                }
                if (!Schema::hasColumn('category_offers', 'end_time')) {
                    $table->time('end_time')->nullable()->after('start_time');
                }
                if (!Schema::hasColumn('category_offers', 'sales_channel')) {
                    $table->string('sales_channel', 20)->default('all')->after('end_time');
                }
            });
        }

        if (Schema::hasTable('product_packs')) {
            Schema::table('product_packs', function (Blueprint $table) {
                if (!Schema::hasColumn('product_packs', 'days_of_week')) {
                    $table->json('days_of_week')->nullable()->after('max_sale_date');
                }
                if (!Schema::hasColumn('product_packs', 'start_time')) {
                    $table->time('start_time')->nullable()->after('days_of_week');
                }
                if (!Schema::hasColumn('product_packs', 'end_time')) {
                    $table->time('end_time')->nullable()->after('start_time');
                }
                if (!Schema::hasColumn('product_packs', 'sales_channel')) {
                    $table->string('sales_channel', 20)->default('all')->after('end_time');
                }
            });
        }

        if (Schema::hasTable('product_pack_items')) {
            if (DB::getDriverName() !== 'sqlite') {
                try {
                    Schema::table('product_pack_items', function (Blueprint $table) {
                        $table->dropForeign(['product_id']);
                    });
                } catch (\Throwable) {
                }
                try {
                    Schema::table('product_pack_items', function (Blueprint $table) {
                        $table->dropUnique('uq_pack_product');
                    });
                } catch (\Throwable) {
                }
            }

            Schema::table('product_pack_items', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable()->change();
                if (!Schema::hasColumn('product_pack_items', 'dish_id')) {
                    $table->unsignedBigInteger('dish_id')->nullable()->after('product_id');
                }
            });

            try {
                Schema::table('product_pack_items', function (Blueprint $table) {
                    $table->index(['pack_id', 'dish_id'], 'idx_pack_dish');
                });
            } catch (\Throwable) {
            }

            if (DB::getDriverName() !== 'sqlite') {
                try {
                    Schema::table('product_pack_items', function (Blueprint $table) {
                        $table->foreign('product_id')->references('id')->on('products')->onDelete('cascade');
                    });
                } catch (\Throwable) {
                }
                if (Schema::hasTable('dishes')) {
                    try {
                        Schema::table('product_pack_items', function (Blueprint $table) {
                            $table->foreign('dish_id')->references('id')->on('dishes')->onDelete('cascade');
                        });
                    } catch (\Throwable) {
                    }
                }
            }
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (!Schema::hasColumn('products', 'exclude_from_promotions')) {
                    $table->boolean('exclude_from_promotions')->default(false);
                }
            });
        }

        if (Schema::hasTable('dishes')) {
            Schema::table('dishes', function (Blueprint $table) {
                if (!Schema::hasColumn('dishes', 'exclude_from_promotions')) {
                    $table->boolean('exclude_from_promotions')->default(false);
                }
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (!Schema::hasColumn('orders', 'applied_coupon_code')) {
                    $table->string('applied_coupon_code', 50)->nullable();
                }
            });
        }
    }

    /**
     * Revierte las mejoras de promociones.
     */
    public function down(): void
    {
        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'applied_coupon_code')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('applied_coupon_code');
            });
        }

        if (Schema::hasTable('dishes') && Schema::hasColumn('dishes', 'exclude_from_promotions')) {
            Schema::table('dishes', function (Blueprint $table) {
                $table->dropColumn('exclude_from_promotions');
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'exclude_from_promotions')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('exclude_from_promotions');
            });
        }

        if (Schema::hasTable('product_pack_items')) {
            Schema::table('product_pack_items', function (Blueprint $table) {
                if (DB::getDriverName() !== 'sqlite') {
                    $table->dropForeign(['dish_id']);
                }
                $table->dropIndex('idx_pack_dish');
                $table->dropColumn('dish_id');
            });
        }

        if (Schema::hasTable('product_packs')) {
            Schema::table('product_packs', function (Blueprint $table) {
                $table->dropColumn(['days_of_week', 'start_time', 'end_time', 'sales_channel']);
            });
        }

        if (Schema::hasTable('category_offers')) {
            Schema::table('category_offers', function (Blueprint $table) {
                $table->dropColumn(['days_of_week', 'start_time', 'end_time', 'sales_channel']);
            });
        }

        if (Schema::hasTable('individual_offers')) {
            Schema::table('individual_offers', function (Blueprint $table) {
                if (DB::getDriverName() !== 'sqlite') {
                    $table->dropForeign(['dish_id']);
                }
                $table->dropIndex('idx_individual_offer_dish');
                $table->dropColumn(['dish_id', 'is_active', 'days_of_week', 'start_time', 'end_time']);
            });
        }

        if (Schema::hasTable('general_promotions')) {
            Schema::table('general_promotions', function (Blueprint $table) {
                $table->dropIndex('idx_general_promotions_coupon');
                $table->dropIndex('idx_general_promotions_active_dates');
                $table->dropColumn([
                    'name',
                    'discount_percentage',
                    'start_date',
                    'end_date',
                    'days_of_week',
                    'start_time',
                    'end_time',
                    'min_order_amount',
                    'coupon_code',
                    'sales_channel',
                    'stackable',
                    'priority',
                ]);
            });
        }
    }
};
