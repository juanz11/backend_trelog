<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (! Schema::hasColumn('shipments', 'payment_status')) {
                $table->string('payment_status')->nullable()->after('payment_method_id'); // pending|paid|failed|refunded|contract
            }
            if (! Schema::hasColumn('shipments', 'payment_intent_id')) {
                $table->string('payment_intent_id')->nullable()->after('payment_status');
            }
            if (! Schema::hasColumn('shipments', 'payment_charge_id')) {
                $table->string('payment_charge_id')->nullable()->after('payment_intent_id');
            }
            if (! Schema::hasColumn('shipments', 'paid_at')) {
                $table->timestamp('paid_at')->nullable()->after('payment_charge_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $cols = ['payment_status', 'payment_intent_id', 'payment_charge_id', 'paid_at'];
            $existing = array_filter($cols, fn ($c) => Schema::hasColumn('shipments', $c));
            if ($existing) {
                $table->dropColumn(array_values($existing));
            }
        });
    }
};
