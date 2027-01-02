<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla central saas_meta_ad_metrics con granularidad diaria por anuncio.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_meta_ad_metrics')) {
            return;
        }

        Schema::create('saas_meta_ad_metrics', function (Blueprint $table) {
            $table->id();
            $table->date('date')->index();
            $table->string('campaign_id', 64)->nullable()->index();
            $table->string('campaign_name', 255)->nullable();
            $table->string('adset_id', 64)->nullable()->index();
            $table->string('adset_name', 255)->nullable();
            $table->string('ad_id', 64);
            $table->string('ad_name', 255)->nullable();
            $table->string('objective', 100)->nullable();
            $table->decimal('spend_usd', 12, 4)->default(0);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('reach')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->unsignedBigInteger('video_plays')->default(0);
            $table->unsignedInteger('messaging_conversations_started')->default(0);
            $table->decimal('cost_per_conversation', 12, 4)->default(0);
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['date', 'ad_id'], 'saas_meta_ad_metrics_date_ad_unique');
        });
    }

    /**
     * Revierte la migración eliminando la tabla saas_meta_ad_metrics.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_meta_ad_metrics');
    }
};
