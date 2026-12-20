<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('users')->cascadeOnDelete();
            $table->date('report_date');
            $table->timestamp('check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->unsignedInteger('shift_minutes')->nullable();
            $table->unsignedSmallInteger('manifests_total')->default(0);
            $table->unsignedSmallInteger('manifests_completed')->default(0);
            $table->unsignedInteger('odometer_start')->nullable();
            $table->unsignedInteger('odometer_end')->nullable();
            $table->unsignedInteger('km_driven')->nullable();
            $table->unsignedTinyInteger('fuel_battery_level')->nullable();
            $table->unsignedSmallInteger('inspections_count')->default(0);
            $table->unsignedSmallInteger('inspections_critical')->default(0);
            $table->unsignedSmallInteger('custody_removed')->default(0);
            $table->unsignedSmallInteger('custody_returned')->default(0);
            $table->unsignedSmallInteger('custody_manual')->default(0);
            $table->unsignedSmallInteger('undelivered_count')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'report_date']);
        });

        Schema::table('custody_logs', function (Blueprint $table) {
            $table->boolean('manual_release')->default(false)->after('signature_hash');
            $table->foreignId('authorized_by')->nullable()->after('manual_release')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('custody_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('authorized_by');
            $table->dropColumn('manual_release');
        });
        Schema::dropIfExists('shift_reports');
    }
};
