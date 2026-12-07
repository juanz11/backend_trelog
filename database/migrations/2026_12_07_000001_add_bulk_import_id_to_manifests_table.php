<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manifests', function (Blueprint $table) {
            $table->foreignId('bulk_import_id')->nullable()->after('origin_manifest_id')->constrained('bulk_imports')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('manifests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bulk_import_id');
        });
    }
};
