<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compartments', function (Blueprint $table) {
            $table->foreignId('manifest_id')->nullable()->after('vehicle_id')->constrained('manifests')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('compartments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manifest_id');
        });
    }
};
