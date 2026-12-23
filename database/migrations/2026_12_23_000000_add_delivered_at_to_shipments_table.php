<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('shipments', 'delivered_at')) {
            Schema::table('shipments', function (Blueprint $table) {
                $table->timestamp('delivered_at')->nullable()->after('assigned_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('shipments', 'delivered_at')) {
            Schema::table('shipments', function (Blueprint $table) {
                $table->dropColumn('delivered_at');
            });
        }
    }
};
