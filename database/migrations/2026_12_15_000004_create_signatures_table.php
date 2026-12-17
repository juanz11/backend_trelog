<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('signatures')) {
            return;
        }
        Schema::create('signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('signer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('custody_session_id')->nullable()->constrained('custody_sessions')->nullOnDelete();
            $table->foreignId('custody_log_id')->nullable()->constrained('custody_logs')->restrictOnDelete();
            $table->string('path');
            $table->string('hash', 64)->index();
            $table->string('mime', 50);
            $table->unsignedInteger('size_bytes');
            $table->timestamp('captured_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signatures');
    }
};
