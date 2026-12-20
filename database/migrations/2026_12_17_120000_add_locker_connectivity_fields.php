<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->string('external_id', 100)->nullable()->after('code');
            $table->timestamp('last_seen_at')->nullable()->after('active');
        });

        Schema::table('compartments', function (Blueprint $table) {
            $table->string('external_id', 100)->nullable()->after('label');
            $table->boolean('key_present')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('compartments', function (Blueprint $table) {
            $table->dropColumn(['external_id', 'key_present']);
        });
        Schema::table('stations', function (Blueprint $table) {
            $table->dropColumn(['external_id', 'last_seen_at']);
        });
    }
};
