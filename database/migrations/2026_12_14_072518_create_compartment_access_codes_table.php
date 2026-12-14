<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('compartment_access_codes')) {
            return;
        }
        Schema::create('compartment_access_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compartment_id')->constrained('compartments')->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained('users')->cascadeOnDelete();
            $table->string('code_hash');
            $table->string('qr_hash');
            $table->timestamp('expires_at')->index();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['compartment_id', 'driver_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compartment_access_codes');
    }
};
