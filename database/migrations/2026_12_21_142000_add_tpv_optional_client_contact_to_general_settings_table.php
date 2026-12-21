<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('general_settings') && !Schema::hasColumn('general_settings', 'tpv_optional_client_contact')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->boolean('tpv_optional_client_contact')->default(false)->after('enable_custom_change_currency');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('general_settings') && Schema::hasColumn('general_settings', 'tpv_optional_client_contact')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->dropColumn('tpv_optional_client_contact');
            });
        }
    }
};
