<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Convierte saas_leads en la base del Centro de Leads: datos de contacto,
     * ubicación normalizada, prioridad, último contacto y nuevos estados comerciales.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_leads')) {
            return;
        }

        Schema::table('saas_leads', function (Blueprint $table) {
            $columns = [
                'external_id' => fn () => $table->string('external_id', 40)->nullable()->unique(),
                'legal_representative' => fn () => $table->string('legal_representative', 180)->nullable(),
                'phone_secondary' => fn () => $table->string('phone_secondary', 40)->nullable(),
                'whatsapp' => fn () => $table->string('whatsapp', 30)->nullable(),
                'email' => fn () => $table->string('email', 180)->nullable(),
                'rif' => fn () => $table->string('rif', 30)->nullable()->index(),
                'business_type' => fn () => $table->string('business_type', 40)->nullable(),
                'category' => fn () => $table->string('category', 60)->nullable(),
                'chain' => fn () => $table->string('chain', 120)->nullable(),
                'state_name' => fn () => $table->string('state_name', 80)->nullable()->index(),
                'city' => fn () => $table->string('city', 120)->nullable(),
                'city_key' => fn () => $table->string('city_key', 120)->nullable()->index(),
                'zone' => fn () => $table->string('zone', 120)->nullable(),
                'region' => fn () => $table->string('region', 80)->nullable(),
                'address' => fn () => $table->text('address')->nullable(),
                'priority' => fn () => $table->string('priority', 20)->default('media')->index(),
                'last_contact_at' => fn () => $table->dateTime('last_contact_at')->nullable()->index(),
                'extra' => fn () => $table->json('extra')->nullable(),
            ];

            foreach ($columns as $name => $definition) {
                if (!Schema::hasColumn('saas_leads', $name)) {
                    $definition();
                }
            }
        });

        // Nuevo estado por defecto del embudo comercial
        Schema::table('saas_leads', function (Blueprint $table) {
            $table->string('status', 30)->default('sin_contactar')->change();
        });

        // Conversión de estados heredados a los nuevos
        $map = [
            'contacted' => 'contactado',
            'demo' => 'demo_agendada',
            'installed' => 'en_seguimiento',
            'paying' => 'cliente',
        ];
        foreach ($map as $old => $new) {
            DB::table('saas_leads')->where('status', $old)->update(['status' => $new]);
        }
    }

    /**
     * Revertir: restaura estados heredados y elimina las columnas del Centro de Leads.
     */
    public function down(): void
    {
        if (!Schema::hasTable('saas_leads')) {
            return;
        }

        $reverse = [
            'sin_contactar' => 'contacted',
            'contactado' => 'contacted',
            'demo_agendada' => 'demo',
            'en_seguimiento' => 'installed',
            'cliente' => 'paying',
            'descartado' => 'contacted',
        ];
        foreach ($reverse as $new => $old) {
            DB::table('saas_leads')->where('status', $new)->update(['status' => $old]);
        }

        Schema::table('saas_leads', function (Blueprint $table) {
            $table->string('status', 30)->default('contacted')->change();
        });

        Schema::table('saas_leads', function (Blueprint $table) {
            $drop = array_values(array_filter([
                'external_id', 'legal_representative', 'phone_secondary', 'whatsapp', 'email', 'rif',
                'business_type', 'category', 'chain', 'state_name', 'city', 'city_key', 'zone', 'region',
                'address', 'priority', 'last_contact_at', 'extra',
            ], fn (string $c) => Schema::hasColumn('saas_leads', $c)));

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
