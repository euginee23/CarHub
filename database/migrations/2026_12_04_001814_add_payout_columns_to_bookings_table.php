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
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('renter_confirmed_pickup_at')->nullable()->after('pickup_notes');
            $table->timestamp('payout_released_at')->nullable()->index()->after('cancellation_reason');
            $table->foreignId('payout_released_by')->nullable()->after('payout_released_at')->constrained('users')->nullOnDelete();
            $table->string('payout_reference')->nullable()->after('payout_released_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payout_released_by');
            $table->dropColumn(['renter_confirmed_pickup_at', 'payout_released_at', 'payout_reference']);
        });
    }
};
