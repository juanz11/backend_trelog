<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            // Revisión de Finanzas para pagos manuales (transferencia, PayPal).
            if (! Schema::hasColumn('shipments', 'payment_reviewed_by')) {
                $table->foreignId('payment_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('shipments', 'payment_reviewed_at')) {
                $table->timestamp('payment_reviewed_at')->nullable();
            }
            if (! Schema::hasColumn('shipments', 'payment_review_note')) {
                $table->string('payment_review_note', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (Schema::hasColumn('shipments', 'payment_reviewed_by')) {
                $table->dropConstrainedForeignId('payment_reviewed_by');
            }
            $table->dropColumn(array_filter(['payment_reviewed_at', 'payment_review_note'], fn ($c) => Schema::hasColumn('shipments', $c)));
        });
    }
};
