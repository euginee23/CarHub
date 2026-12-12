<?php

namespace App\Models;

use App\Enums\SafetyAlertKind;
use Database\Factories\SafetyAlertFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A renter's call for help during a trip, sent to the rental company and
 * CarHub's administrators with where the renter was.
 *
 * @property int $id
 * @property int $booking_id
 * @property int $user_id
 * @property SafetyAlertKind $kind
 * @property string|null $message
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string|null $location_source Where the position came from: the renter's phone or the vehicle's tracker.
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property string|null $resolution_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Booking $booking
 * @property-read User $user
 * @property-read User|null $resolver
 */
#[Fillable(['kind', 'message', 'latitude', 'longitude', 'location_source'])]
class SafetyAlert extends Model
{
    /** @use HasFactory<SafetyAlertFactory> */
    use HasFactory;

    /**
     * The position came from the renter's phone.
     */
    public const string SOURCE_PHONE = 'phone';

    /**
     * The position came from the vehicle's GPS tracker.
     */
    public const string SOURCE_TRACKER = 'tracker';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => SafetyAlertKind::class,
            'latitude' => 'float',
            'longitude' => 'float',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * The trip the alert was raised on.
     *
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * The renter who asked for help.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who marked the alert as handled.
     *
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * Alerts nobody has handled yet.
     *
     * @param  Builder<SafetyAlert>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('resolved_at');
    }

    /**
     * Whether the alert still needs someone to act on it.
     */
    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }

    /**
     * Whether the alert carries a position.
     */
    public function hasLocation(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    /**
     * A link that opens the position in any maps app, no API key needed.
     */
    public function mapUrl(): ?string
    {
        return $this->hasLocation()
            ? 'https://www.google.com/maps/search/?api=1&query='.$this->latitude.','.$this->longitude
            : null;
    }
}
