<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\FuelType;
use App\Enums\RegistrationStatus;
use App\Enums\Transmission;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Support\Geo;
use Carbon\CarbonInterface;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $company_id
 * @property string $slug
 * @property string $brand
 * @property string $model
 * @property int $year
 * @property string|null $plate_number LTO plate, normalized like "ABC 1234".
 * @property Carbon|null $registration_expires_on When the OR/CR registration lapses.
 * @property VehicleType $type
 * @property Transmission $transmission
 * @property FuelType $fuel
 * @property int $seats
 * @property int $price_per_day
 * @property string $description
 * @property array<int, string> $features
 * @property string $location
 * @property float|null $latitude
 * @property float|null $longitude
 * @property int|null $travel_radius_km The free travel area around the pickup point; null means no limit.
 * @property int $out_of_area_rate_per_km What each kilometre beyond the free area costs, counted both ways.
 * @property VehicleStatus $status
 * @property Carbon|null $moderated_at
 * @property string|null $moderation_reason
 * @property bool $instant_book
 * @property bool $featured
 * @property float $rating
 * @property int $reviews_count
 * @property int $trips_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read string $name
 * @property float|null $distance_km Set on search results that have an origin.
 * @property float|null $similarity Set on content-based matches.
 * @property-read User $company
 * @property-read Collection<int, VehiclePhoto> $photos
 * @property-read VehiclePhoto|null $coverPhoto
 * @property-read Collection<int, VehicleBlackout> $blackouts
 * @property-read Collection<int, Booking> $bookings
 * @property-read GpsDevice|null $gpsDevice
 * @property-read Collection<int, Review> $reviews
 * @property-read Collection<int, VerificationDocument> $registrationDocuments
 * @property-read VerificationDocument|null $latestRegistration
 */
#[Fillable([
    'brand', 'model', 'year', 'plate_number', 'registration_expires_on', 'type', 'transmission', 'fuel', 'seats', 'price_per_day',
    'description', 'features', 'location', 'latitude', 'longitude', 'travel_radius_km', 'out_of_area_rate_per_km', 'status', 'instant_book',
])]
class Vehicle extends Model
{
    /** @use HasFactory<VehicleFactory> */
    use HasFactory;

    /**
     * The features rental companies can tick when describing their vehicle.
     *
     * @var array<int, string>
     */
    public const array FEATURE_OPTIONS = [
        'Air conditioning', 'Bluetooth audio', 'Apple CarPlay', 'Android Auto', 'Dashcam',
        'GPS tracker', 'USB charging', 'Reverse camera', 'Cruise control', 'Roof rack',
        'Child seat', 'Sliding doors',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'features' => '[]',
    ];

    /**
     * Bootstrap the model and its traits.
     */
    protected static function booted(): void
    {
        static::creating(function (Vehicle $vehicle): void {
            $vehicle->slug ??= static::uniqueSlugFor($vehicle);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'type' => VehicleType::class,
            'transmission' => Transmission::class,
            'fuel' => FuelType::class,
            'seats' => 'integer',
            'price_per_day' => 'integer',
            'features' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'travel_radius_km' => 'integer',
            'out_of_area_rate_per_km' => 'integer',
            'status' => VehicleStatus::class,
            'moderated_at' => 'datetime',
            'registration_expires_on' => 'date',
            'instant_book' => 'boolean',
            'featured' => 'boolean',
            'rating' => 'float',
            'reviews_count' => 'integer',
            'trips_count' => 'integer',
        ];
    }

    /**
     * The display name of the vehicle, e.g. "Toyota Vios".
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => trim($this->brand.' '.$this->model));
    }

    /**
     * The verified rental company listing the vehicle.
     *
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_id');
    }

    /**
     * The pattern of a Philippine private vehicle plate, as stored: three letters,
     * a space, and three or four digits (e.g. "ABC 1234").
     */
    public const string PLATE_PATTERN = '/^[A-Z]{3} \d{3,4}$/';

    /**
     * Write a plate number the way the LTO prints it: "abc-1234" becomes "ABC 1234".
     */
    public static function normalizePlate(string $plate): string
    {
        $compact = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($plate)) ?? '';

        return preg_match('/^([A-Z]+)(\d+)$/', $compact, $parts) === 1 ? $parts[1].' '.$parts[2] : $compact;
    }

    /**
     * Whether the rental company limits where the vehicle may be taken.
     */
    public function hasTravelLimit(): bool
    {
        return $this->travel_radius_km !== null;
    }

    /**
     * What a trip to a destination the given distance from the pickup point costs
     * on top of the rent: each whole kilometre beyond the free area, there and back.
     */
    public function outOfAreaFeeFor(?float $distanceKm): int
    {
        if (! $this->hasTravelLimit() || $distanceKm === null || $distanceKm <= $this->travel_radius_km) {
            return 0;
        }

        return (int) ceil($distanceKm - $this->travel_radius_km) * 2 * $this->out_of_area_rate_per_km;
    }

    /**
     * The OR/CR scans the rental company uploaded for this vehicle.
     *
     * @return MorphMany<VerificationDocument, $this>
     */
    public function registrationDocuments(): MorphMany
    {
        return $this->morphMany(VerificationDocument::class, 'documentable');
    }

    /**
     * The newest OR/CR upload, which is the one that counts.
     *
     * @return MorphOne<VerificationDocument, $this>
     */
    public function latestRegistration(): MorphOne
    {
        return $this->morphOne(VerificationDocument::class, 'documentable')->latestOfMany();
    }

    /**
     * Where the vehicle's registration stands: an expired registration counts as
     * expired whatever the administrator said about the OR/CR.
     */
    public function registrationStatus(): RegistrationStatus
    {
        $document = $this->latestRegistration;

        return match (true) {
            $document === null || $this->plate_number === null => RegistrationStatus::Missing,
            $this->registration_expires_on?->isPast() && ! $this->registration_expires_on->isToday() => RegistrationStatus::Expired,
            $document->status === DocumentStatus::Approved => RegistrationStatus::Verified,
            $document->status === DocumentStatus::Rejected => RegistrationStatus::Rejected,
            default => RegistrationStatus::Pending,
        };
    }

    /**
     * The listing photos, in display order.
     *
     * @return HasMany<VehiclePhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(VehiclePhoto::class)->orderBy('position');
    }

    /**
     * The first photo, used on cards and as the hero image.
     *
     * @return HasOne<VehiclePhoto, $this>
     */
    public function coverPhoto(): HasOne
    {
        return $this->hasOne(VehiclePhoto::class)->oldestOfMany('position');
    }

    /**
     * The date ranges the rental company has blocked the vehicle for.
     *
     * @return HasMany<VehicleBlackout, $this>
     */
    public function blackouts(): HasMany
    {
        return $this->hasMany(VehicleBlackout::class)->orderBy('starts_on');
    }

    /**
     * Every booking made on the vehicle.
     *
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * The GPS tracker fitted to the vehicle.
     *
     * @return HasOne<GpsDevice, $this>
     */
    public function gpsDevice(): HasOne
    {
        return $this->hasOne(GpsDevice::class);
    }

    /**
     * Renters' reviews of the vehicle, newest first.
     *
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class)->latest();
    }

    /**
     * Only vehicles that are publicly listed for rent by a rental company in good standing.
     *
     * @param  Builder<Vehicle>  $query
     */
    public function scopeListed(Builder $query): void
    {
        $query->where('status', VehicleStatus::Listed)
            ->whereNotIn('company_id', User::query()->whereNotNull('suspended_at')->select('id'));
    }

    /**
     * Match every word of the term against the name, body type, location, or
     * rental company.
     *
     * @param  Builder<Vehicle>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        foreach (Str::of($term)->squish()->explode(' ')->filter() as $word) {
            $query->where(function (Builder $query) use ($word): void {
                foreach (['brand', 'model', 'type', 'location'] as $column) {
                    $query->orWhere($column, 'like', '%'.$word.'%');
                }

                $query->orWhereIn('company_id', User::query()
                    ->where(fn (Builder $query) => $query->where('company_name', 'like', '%'.$word.'%')->orWhere('name', 'like', '%'.$word.'%'))
                    ->select('id'));
            });
        }
    }

    /**
     * Only vehicles with at least the given number of seats.
     *
     * @param  Builder<Vehicle>  $query
     */
    public function scopeSeatsAtLeast(Builder $query, int $seats): void
    {
        $query->where('seats', '>=', $seats);
    }

    /**
     * Only vehicles whose daily rate does not exceed the given amount.
     *
     * @param  Builder<Vehicle>  $query
     */
    public function scopeMaxPrice(Builder $query, int $price): void
    {
        $query->where('price_per_day', '<=', $price);
    }

    /**
     * Only vehicles free for the whole of the given rental window: no day of it is
     * blocked by the rental company, and no booking that holds the vehicle overlaps it.
     *
     * @param  Builder<Vehicle>  $query
     */
    public function scopeAvailableBetween(Builder $query, CarbonInterface $from, CarbonInterface $to, ?int $ignoreBookingId = null): void
    {
        $query
            ->whereNotIn(
                $this->qualifyColumn('id'),
                VehicleBlackout::query()->overlapping($from->toDateString(), $to->toDateString())->select('vehicle_id'),
            )
            ->whereNotIn(
                $this->qualifyColumn('id'),
                Booking::query()
                    ->holdingVehicle()
                    ->overlapping($from, $to)
                    ->when($ignoreBookingId, fn (Builder $query, int $id) => $query->whereKeyNot($id))
                    ->select('vehicle_id'),
            );
    }

    /**
     * Only pinned vehicles inside the box around a point. This is a cheap SQL
     * pre-filter; use distanceFrom() for the exact radius check.
     *
     * @param  Builder<Vehicle>  $query
     */
    public function scopeNear(Builder $query, float $latitude, float $longitude, float $radiusKm): void
    {
        $box = Geo::boundingBox($latitude, $longitude, $radiusKm);

        $query->whereBetween('latitude', [$box['minLat'], $box['maxLat']])
            ->whereBetween('longitude', [$box['minLng'], $box['maxLng']]);
    }

    /**
     * The straight-line distance from a point to the vehicle's pickup pin, in kilometres.
     */
    public function distanceFrom(float $latitude, float $longitude): ?float
    {
        if ($this->latitude === null || $this->longitude === null) {
            return null;
        }

        return Geo::distanceInKm($latitude, $longitude, $this->latitude, $this->longitude);
    }

    /**
     * Determine whether the vehicle is publicly listed by a rental company in good standing.
     */
    public function isListed(): bool
    {
        return $this->status === VehicleStatus::Listed && ! $this->company->isSuspended();
    }

    /**
     * Whether an administrator took the listing down and has not yet allowed it back.
     */
    public function isTakenDown(): bool
    {
        return $this->moderated_at !== null;
    }

    /**
     * Build a slug from the vehicle's name and year that no other vehicle uses.
     */
    public static function uniqueSlugFor(Vehicle $vehicle): string
    {
        $base = Str::slug($vehicle->brand.' '.$vehicle->model.' '.$vehicle->year);
        $slug = $base;
        $suffix = 2;

        while (static::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
