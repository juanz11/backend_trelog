<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compartments', function (Blueprint $table) {
            $table->unsignedSmallInteger('failed_attempts')->default(0)->after('blocked_reason');
            $table->timestamp('last_failed_attempt_at')->nullable()->after('failed_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('compartments', function (Blueprint $table) {
            $table->dropColumn(['failed_attempts', 'last_failed_attempt_at']);
        });
    }
};
