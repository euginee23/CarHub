<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CarHub ran on UTC until Dec 4, 2026, and now runs on Philippine time
 * (config/app.php). Pickup and return times were always typed by people as
 * local wall-clock times, so they are already right. Every time CarHub
 * recorded by itself ("now": when something was paid, approved, handed over,
 * created, ...) was written as a UTC wall-clock time and moves 8 hours
 * forward, so it keeps meaning the same moment. Manila has no daylight
 * saving, so the offset is always exactly 8 hours.
 */
return new class extends Migration
{
    /**
     * Hours between UTC and Philippine time.
     */
    protected const string OFFSET_HOURS = '8';

    /**
     * Every date-time column CarHub fills with its own clock. Left out on
     * purpose: bookings.pickup_at and bookings.return_at, which people type.
     *
     * @var array<string, array<int, string>>
     */
    protected const array RECORDED = [
        'activity_logs' => ['created_at'],
        'booking_status_changes' => ['created_at'],
        'bookings' => ['approved_at', 'terms_accepted_at', 'payment_due_at', 'picked_up_at', 'renter_confirmed_pickup_at', 'returned_at', 'cancelled_at', 'payout_released_at', 'created_at', 'updated_at'],
        'company_applications' => ['reviewed_at', 'created_at', 'updated_at'],
        'demand_forecasts' => ['created_at', 'updated_at'],
        'failed_jobs' => ['failed_at'],
        'gps_devices' => ['last_seen_at', 'created_at', 'updated_at'],
        'notifications' => ['read_at', 'created_at', 'updated_at'],
        'password_reset_tokens' => ['created_at'],
        'payments' => ['paid_at', 'created_at', 'updated_at'],
        'rental_contracts' => ['renter_signed_at', 'created_at', 'updated_at'],
        'renter_preferences' => ['created_at', 'updated_at'],
        'reviews' => ['created_at', 'updated_at'],
        'terms_versions' => ['published_at', 'created_at', 'updated_at'],
        'users' => ['email_verified_at', 'company_verified_at', 'suspended_at', 'created_at', 'updated_at'],
        'vehicle_blackouts' => ['created_at', 'updated_at'],
        'vehicle_locations' => ['recorded_at', 'created_at'],
        'vehicle_photos' => ['created_at', 'updated_at'],
        'vehicle_views' => ['viewed_at'],
        'vehicles' => ['moderated_at', 'created_at', 'updated_at'],
        'verification_documents' => ['reviewed_at', 'created_at', 'updated_at'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->shift(forward: true);

        // A payment deadline is capped at the return time, which did not move.
        if (Schema::hasTable('bookings')) {
            DB::table('bookings')
                ->whereNotNull('payment_due_at')
                ->whereColumn('payment_due_at', '>', 'return_at')
                ->update(['payment_due_at' => DB::raw('return_at')]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->shift(forward: false);
    }

    /**
     * Move every recorded time forward to Philippine time, or back to UTC.
     */
    protected function shift(bool $forward): void
    {
        foreach (self::RECORDED as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                DB::table($table)->whereNotNull($column)->update([$column => DB::raw($this->moved($column, $forward))]);
            }
        }
    }

    /**
     * SQL for the column moved by the offset. Column names only ever come
     * from RECORDED, so the SQL is built from literals alone.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    protected function moved(string $column, bool $forward): string
    {
        $sign = $forward ? '+' : '-';

        return match (DB::getDriverName()) {
            'sqlite' => 'datetime('.$column.", '".$sign.self::OFFSET_HOURS." hours')",
            'pgsql' => $column.' '.$sign." interval '".self::OFFSET_HOURS." hours'",
            default => 'DATE_ADD('.$column.', INTERVAL '.$sign.self::OFFSET_HOURS.' HOUR)',
        };
    }
};
