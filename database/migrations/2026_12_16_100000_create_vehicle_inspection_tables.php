<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehicle_inspections')) {
            Schema::create('vehicle_inspections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('driver_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('vehicle_id')->constrained('vehicles')->restrictOnDelete();
                $table->foreignId('delivery_route_id')->nullable()->constrained('routes')->nullOnDelete();
                $table->unsignedBigInteger('odometer_start');
                $table->string('photo_front_path');
                $table->string('photo_rear_path');
                $table->string('photo_left_path');
                $table->string('photo_right_path');
                $table->foreignId('signature_id')->nullable()->constrained('signatures')->nullOnDelete();
                $table->boolean('has_critical_defect')->default(false)->index();
                $table->timestamp('submitted_at')->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vehicle_inspection_items')) {
            Schema::create('vehicle_inspection_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('vehicle_inspection_id')->constrained('vehicle_inspections')->cascadeOnDelete();
                // tires|brakes|lights|mirrors|fluids|fuel_battery|odometer|safety_equipment|
                // cargo_area|prior_damage|documents|steering|seatbelts|wipers
                $table->string('key', 40);
                // ok|minor|critical
                $table->string('status', 10);
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->unique(['vehicle_inspection_id', 'key']);
            });
        }

        if (! Schema::hasColumn('vehicles', 'safety_hold')) {
            Schema::table('vehicles', function (Blueprint $table) {
                $table->boolean('safety_hold')->default(false)->index()->after('ownership');
                $table->string('safety_hold_reason', 500)->nullable()->after('safety_hold');
                $table->timestamp('safety_hold_at')->nullable()->after('safety_hold_reason');
            });
        }
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn(['safety_hold', 'safety_hold_reason', 'safety_hold_at']);
        });
        Schema::dropIfExists('vehicle_inspection_items');
        Schema::dropIfExists('vehicle_inspections');
    }
};
