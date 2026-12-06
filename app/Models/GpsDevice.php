<?php

namespace App\Models;

use Database\Factories\GpsDeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A GPS tracker (an ESP32 or similar). It authenticates with a bearer token;
 * only the token's SHA-256 hash is stored.
 *
 * Hardware trackers enroll themselves by IMEI (EnrollTracker) and start out with
 * no company or vehicle; an admin gives them to a rental company, which fits
 * them to one of its vehicles. Trackers paired from a vehicle's page have no IMEI.
 *
 * @property int $id
 * @property int|null $vehicle_id
 * @property int|null $company_id
 * @property string|null $imei
 * @property string|null $model
 * @property string|null $firmware
 * @property string|null $label
 * @property string|null $token_hash Null for an enrolled tracker waiting to enroll again.
 * @property Carbon|null $last_seen_at
 * @property float|null $last_latitude
 * @property float|null $last_longitude
 * @property bool|null $gps_fix Null until the tracker reports its GPS state.
 * @property int|null $satellites
 * @property float|null $hdop
 * @property Carbon|null $last_fix_at
 * @property int|null $battery_percent
 * @property int|null $signal_dbm
 * @property string|null $network
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Vehicle|null $vehicle
 * @property-read User|null $company
 */
#[Fillable(['label'])]
#[Hidden(['token_hash'])]
class GpsDevice extends Model
{
    /** @use HasFactory<GpsDeviceFactory> */
    use HasFactory;

    /**
     * A tracker that has not reported for this long is shown as offline.
     */
    public const int ONLINE_SECONDS = 60;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'last_latitude' => 'float',
            'last_longitude' => 'float',
            'gps_fix' => 'boolean',
            'satellites' => 'integer',
            'hdop' => 'float',
            'last_fix_at' => 'datetime',
            'battery_percent' => 'integer',
            'signal_dbm' => 'integer',
        ];
    }

    /**
     * The vehicle the tracker is fitted to.
     *
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /**
     * The rental company the tracker was given to.
     *
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_id');
    }

    /**
     * Find the device a plain-text token belongs to.
     */
    public static function findByToken(string $token): ?self
    {
        return static::firstWhere('token_hash', static::hashToken($token));
    }

    /**
     * Generate a new plain-text device token.
     */
    public static function newToken(): string
    {
        return 'gps_'.Str::random(40);
    }

    /**
     * Hash a plain-text token for storage and lookup.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Whether the tracker has reported recently enough to be considered online.
     */
    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }

    /**
     * Whether this is a hardware tracker that enrolled itself by IMEI.
     */
    public function isEnrolled(): bool
    {
        return $this->imei !== null;
    }

    /**
     * Whether the tracker currently has a GPS fix: it is online and its last report had one.
     */
    public function hasFix(): bool
    {
        return $this->isOnline() && $this->gps_fix === true;
    }

    /**
     * Whether a position has ever been reported.
     */
    public function hasPosition(): bool
    {
        return $this->last_latitude !== null && $this->last_longitude !== null;
    }

    /**
     * The name to show for the tracker: its label, or its model and the end of its IMEI.
     */
    public function displayName(): string
    {
        if (filled($this->label)) {
            return $this->label;
        }

        return $this->imei !== null
            ? trim(($this->model ?? __('Tracker')).' ···'.substr($this->imei, -6))
            : __('GPS tracker');
    }

    /**
     * A plain-words rating of the mobile signal, or null when unknown.
     */
    public function signalQuality(): ?string
    {
        if ($this->signal_dbm === null || $this->signal_dbm === 0) {
            return null;
        }

        return match (true) {
            $this->signal_dbm >= -70 => __('Excellent'),
            $this->signal_dbm >= -85 => __('Good'),
            $this->signal_dbm >= -100 => __('Fair'),
            default => __('Poor'),
        };
    }
}
