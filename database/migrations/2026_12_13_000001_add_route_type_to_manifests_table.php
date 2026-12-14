<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('manifests', 'route_type')) {
            Schema::table('manifests', function (Blueprint $table) {
                // hub = recogida → hub → entrega; directo = recogida → entrega sin pasar por hub.
                $table->string('route_type', 20)->default('hub')->after('bulk_import_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('manifests', 'route_type')) {
            Schema::table('manifests', function (Blueprint $table) {
                $table->dropColumn('route_type');
            });
        }
    }
};
