<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('driver_profiles', 'last_check_in_at')) {
            Schema::table('driver_profiles', function (Blueprint $table) {
                $table->timestamp('last_check_in_at')->nullable()->after('available');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('driver_profiles', 'last_check_in_at')) {
            Schema::table('driver_profiles', function (Blueprint $table) {
                $table->dropColumn('last_check_in_at');
            });
        }
    }
};
