<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('payout_method', 10)->nullable()->after('company_address');
            $table->string('payout_account_name', 100)->nullable()->after('payout_method');
            $table->string('payout_account_number', 40)->nullable()->after('payout_account_name');
            $table->string('payout_bank_name', 100)->nullable()->after('payout_account_number');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->string('payout_destination')->nullable()->after('payout_reference');
            $table->string('refund_method', 10)->nullable()->after('refund_reason');
            $table->string('refund_account_name', 100)->nullable()->after('refund_method');
            $table->string('refund_account_number', 40)->nullable()->after('refund_account_name');
            $table->string('refund_bank_name', 100)->nullable()->after('refund_account_number');
            $table->timestamp('refund_sent_at')->nullable()->after('refund_bank_name');
            $table->string('refund_reference', 100)->nullable()->after('refund_sent_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['payout_method', 'payout_account_name', 'payout_account_number', 'payout_bank_name']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['payout_destination', 'refund_method', 'refund_account_name', 'refund_account_number', 'refund_bank_name', 'refund_sent_at', 'refund_reference']);
        });
    }
};
