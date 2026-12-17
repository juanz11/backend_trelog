<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('post_trip_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->foreignId('manifest_id')->nullable()->constrained('manifests')->nullOnDelete();
            $table->foreignId('route_id')->nullable()->constrained('routes')->nullOnDelete();
            $table->unsignedInteger('odometer_end');
            $table->unsignedTinyInteger('fuel_battery_level');
            $table->boolean('new_damage')->default(false);
            $table->string('damage_note', 500)->nullable();
            $table->string('damage_photo_path')->nullable();
            $table->unsignedSmallInteger('undelivered_count')->default(0);
            $table->string('undelivered_note', 500)->nullable();
            $table->foreignId('signature_id')->nullable()->constrained('signatures')->nullOnDelete();
            $table->timestamp('submitted_at')->useCurrent();
            $table->timestamps();
        });

        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->timestamp('last_check_out_at')->nullable()->after('last_check_in_at');
        });
    }

    public function down(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->dropColumn('last_check_out_at');
        });
        Schema::dropIfExists('post_trip_reports');
    }
};
