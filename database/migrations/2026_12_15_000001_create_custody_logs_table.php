<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('custody_logs')) {
            return;
        }
        Schema::create('custody_logs', function (Blueprint $table) {
            $table->id();
            // vehicle_key|mailbox_key|fuel_card|access_card|scanner|packages|documents|phone
            $table->string('item_type')->index();
            $table->foreignId('driver_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('station_id')->nullable()->constrained('stations')->restrictOnDelete();
            $table->foreignId('compartment_id')->nullable()->constrained('compartments')->restrictOnDelete();
            $table->foreignId('route_id')->nullable()->constrained('routes')->restrictOnDelete();
            $table->timestamp('recorded_at')->index();
            $table->string('signature_hash', 64);
            $table->string('previous_hash', 64)->nullable();
            $table->string('entry_hash', 64)->unique();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['driver_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custody_logs');
    }
};
