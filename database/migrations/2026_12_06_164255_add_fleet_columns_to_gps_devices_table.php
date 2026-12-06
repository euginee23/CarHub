<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Hardware trackers now enroll themselves by IMEI and
     * show up before anyone pairs them: an admin gives each one to a rental
     * company, which fits it to one of its vehicles. So a tracker may have no
     * vehicle (and outlives a deleted vehicle), may be waiting for a token, and
     * reports its GPS, battery and signal state with each ping.
     */
    public function up(): void
    {
        Schema::table('gps_devices', function (Blueprint $table) {
            $table->dropForeign(['vehicle_id']);
        });

        Schema::table('gps_devices', function (Blueprint $table) {
            $table->foreignId('vehicle_id')->nullable()->change();
            $table->foreign('vehicle_id')->references('id')->on('vehicles')->nullOnDelete();
            $table->string('token_hash', 64)->nullable()->change();

            $table->foreignId('company_id')->nullable()->after('vehicle_id')->constrained('users')->nullOnDelete();
            $table->string('imei', 20)->nullable()->unique()->after('company_id');
            $table->string('model', 40)->nullable()->after('imei');
            $table->string('firmware', 40)->nullable()->after('model');
            $table->boolean('gps_fix')->nullable()->after('last_longitude');
            $table->unsignedTinyInteger('satellites')->nullable()->after('gps_fix');
            $table->decimal('hdop', 5, 2)->nullable()->after('satellites');
            $table->timestamp('last_fix_at')->nullable()->after('hdop');
            $table->unsignedTinyInteger('battery_percent')->nullable()->after('last_fix_at');
            $table->smallInteger('signal_dbm')->nullable()->after('battery_percent');
            $table->string('network', 40)->nullable()->after('signal_dbm');
        });

        // Trackers paired before this belong to the company of the vehicle they are fitted to.
        DB::table('gps_devices')->whereNotNull('vehicle_id')->update([
            'company_id' => DB::raw('(select company_id from vehicles where vehicles.id = gps_devices.vehicle_id)'),
        ]);
    }

    /**
     * Reverse the migrations. Trackers without a vehicle or a token cannot exist
     * in the old schema, so they are removed.
     */
    public function down(): void
    {
        DB::table('gps_devices')->whereNull('vehicle_id')->orWhereNull('token_hash')->delete();

        Schema::table('gps_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
            $table->dropUnique(['imei']);
            $table->dropColumn(['imei', 'model', 'firmware', 'gps_fix', 'satellites', 'hdop', 'last_fix_at', 'battery_percent', 'signal_dbm', 'network']);
            $table->dropForeign(['vehicle_id']);
        });

        Schema::table('gps_devices', function (Blueprint $table) {
            $table->foreignId('vehicle_id')->nullable(false)->change();
            $table->foreign('vehicle_id')->references('id')->on('vehicles')->cascadeOnDelete();
            $table->string('token_hash', 64)->nullable(false)->change();
        });
    }
};
