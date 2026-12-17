<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('custody_sessions')) {
            return;
        }
        Schema::create('custody_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compartment_id')->constrained('compartments')->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('route_id')->nullable()->constrained('routes')->nullOnDelete();
            // vehicle_key|mailbox_key|fuel_card|access_card|scanner|packages|documents|phone
            $table->string('item_type');
            // sealed|open|in_possession|return_open|returned
            $table->string('state')->default('sealed')->index();
            $table->string('last_event')->nullable();
            $table->timestamp('door_opened_at')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();

            $table->index(['compartment_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custody_sessions');
    }
};
