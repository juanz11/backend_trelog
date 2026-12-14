<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('compartments')) {
            return;
        }
        Schema::create('compartments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('station_id')->constrained('stations')->cascadeOnDelete();
            $table->string('label');
            // available|occupied|security_blocked
            $table->string('status')->default('available')->index();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('blocked_reason')->nullable();
            $table->timestamps();

            $table->unique(['station_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compartments');
    }
};
