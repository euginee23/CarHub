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
            $table->string('destination', 150)->nullable()->after('pickup_location');
            $table->decimal('destination_latitude', 10, 7)->nullable()->after('destination');
            $table->decimal('destination_longitude', 10, 7)->nullable()->after('destination_latitude');
            $table->decimal('destination_km', 8, 1)->nullable()->after('destination_longitude');
            $table->unsignedInteger('out_of_area_fee')->default(0)->after('subtotal');
            $table->timestamp('left_area_at')->nullable()->after('return_notes');
            $table->decimal('farthest_km', 8, 1)->nullable()->after('left_area_at');
            $table->unsignedInteger('excess_distance_fee')->default(0)->after('farthest_km');
            $table->timestamp('excess_fee_settled_at')->nullable()->after('excess_distance_fee');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn([
                'destination', 'destination_latitude', 'destination_longitude', 'destination_km', 'out_of_area_fee',
                'left_area_at', 'farthest_km', 'excess_distance_fee', 'excess_fee_settled_at',
            ]);
        });
    }
};
