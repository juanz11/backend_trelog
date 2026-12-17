<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routes', function (Blueprint $table) {
            if (! Schema::hasColumn('routes', 'scheduled_departure_at')) {
                $table->timestamp('scheduled_departure_at')->nullable()->after('date_label');
            }
            if (! Schema::hasColumn('routes', 'departed_at')) {
                $table->timestamp('departed_at')->nullable()->after('scheduled_departure_at');
            }
            if (! Schema::hasColumn('routes', 'estimated_distance_km')) {
                $table->decimal('estimated_distance_km', 8, 2)->nullable()->after('departed_at');
            }
            if (! Schema::hasColumn('routes', 'estimated_duration_min')) {
                $table->unsignedInteger('estimated_duration_min')->nullable()->after('estimated_distance_km');
            }
            if (! Schema::hasColumn('routes', 'actual_distance_km')) {
                $table->decimal('actual_distance_km', 8, 3)->default(0)->after('estimated_duration_min');
            }
            if (! Schema::hasColumn('routes', 'actual_drive_seconds')) {
                $table->unsignedInteger('actual_drive_seconds')->default(0)->after('actual_distance_km');
            }
        });
    }

    public function down(): void
    {
        Schema::table('routes', function (Blueprint $table) {
            $table->dropColumn([
                'scheduled_departure_at',
                'departed_at',
                'estimated_distance_km',
                'estimated_duration_min',
                'actual_distance_km',
                'actual_drive_seconds',
            ]);
        });
    }
};
