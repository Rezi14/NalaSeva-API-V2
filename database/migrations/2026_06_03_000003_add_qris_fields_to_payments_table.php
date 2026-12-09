<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->text('qris_payload')->nullable()->after('payment_proof');
            $table->timestamp('qris_expires_at')->nullable()->after('qris_payload');
            $table->string('gateway_reference')->nullable()->index()->after('qris_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['gateway_reference']);
            $table->dropColumn(['qris_payload', 'qris_expires_at', 'gateway_reference']);
        });
    }
};
