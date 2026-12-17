<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custody_logs', function (Blueprint $table) {
            $table->foreignId('custody_session_id')->nullable()->after('id')->constrained('custody_sessions')->restrictOnDelete();
            // removed|returned
            $table->string('action')->nullable()->after('item_type');
        });
    }

    public function down(): void
    {
        Schema::table('custody_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('custody_session_id');
            $table->dropColumn('action');
        });
    }
};
