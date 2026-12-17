<?php

namespace App\Models;

use App\Enums\BookingStatus;
use App\Enums\FuelLevel;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Enums\RefundRequestType;
use App\Support\Geo;
use App\Support\TransferAccount;
use Database\Factories\BookingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $reference
 * @property int $renter_id
 * @property int $company_id
 * @property int $vehicle_id
 * @property Carbon $pickup_at
 * @property Carbon $return_at
 * @property string $pickup_location
 * @property string|null $destination Where the renter said they are taking the vehicle.
 * @property float|null $destination_latitude
 * @property float|null $destination_longitude
 * @property float|null $destination_km How far the destination is from the pickup point, in a straight line.
 * @property int $daily_rate
 * @property int $days
 * @property int $subtotal The rental company's share: the rent plus any out-of-area fee.
 * @property int $out_of_area_fee What the trip to a destination beyond the vehicle's free travel area added.
 * @property int $service_fee
 * @property int $total
 * @property BookingStatus $status
 * @property string|null $renter_notes
 * @property Carbon|null $approved_at
 * @property string|null $decline_reason
 * @property int|null $terms_version_id
 * @property Carbon|null $terms_accepted_at
 * @property string|null $terms_accepted_ip
 * @property Carbon|null $payment_due_at
 * @property Carbon|null $picked_up_at
 * @property int|null $pickup_odometer
 * @property FuelLevel|null $pickup_fuel
 * @property string|null $pickup_notes
 * @property Carbon|null $renter_confirmed_pickup_at When the renter confirmed in CarHub that they have the vehicle.
 * @property Carbon|null $renter_returned_at When the renter said in CarHub that they left the vehicle back with the company.
 * @property string|null $renter_return_notes
 * @property Carbon|null $returned_at
 * @property int|null $return_odometer
 * @property FuelLevel|null $return_fuel
 * @property string|null $return_notes
 * @property Carbon|null $left_area_at When the GPS tracker first placed the vehicle beyond the agreed travel area.
 * @property float|null $farthest_km The farthest the tracker placed the vehicle from the pickup point.
 * @property int $excess_distance_fee What the renter owes the rental company for going beyond the agreed area.
 * @property Carbon|null $excess_fee_settled_at When the rental company recorded that the renter paid the excess fee.
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancellation_reason
 * @property Carbon|null $payout_released_at When an administrator released the rental company's share.
 * @property int|null $payout_released_by
 * @property string|null $payout_reference The transfer reference the administrator noted, e.g. a GCash reference number.
 * @property string|null $payout_destination Where the payout was sent, as it read at the time, e.g. "GCash 0917… (Name)".
 * @property Carbon|null $refund_requested_at When the renter asked for a refund (an emergency, no vehicle, a wrong or broken one).
 * @property RefundRequestType|null $refund_request_type Why they asked; null on requests made before Dec 16, 2026.
 * @property string|null $refund_request_reason
 * @property string|null $refund_company_response The rental company's side of the renter's refund request.
 * @property Carbon|null $refund_company_responded_at
 * @property Carbon|null $refund_request_declined_at
 * @property string|null $refund_request_decline_note
 * @property Carbon|null $refunded_at When an administrator decided to refund the renter instead of paying the rental company.
 * @property int|null $refunded_by
 * @property string|null $refund_reason
 * @property string|null $refund_method Where the renter wants the refund: gcash, maya or bank (App\Enums\TransferMethod).
 * @property string|null $refund_account_name
 * @property string|null $refund_account_number
 * @property string|null $refund_bank_name
 * @property Carbon|null $refund_sent_at When an administrator recorded sending the refund.
 * @property string|null $refund_reference The transfer reference of the refund, e.g. a GCash reference number.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $renter
 * @property-read User $company
 * @property-read Vehicle $vehicle
 * @property-read TermsVersion|null $termsVersion
 * @property-read RentalContract|null $contract
 * @property-read Collection<int, BookingStatusChange> $statusChanges
 * @property-read Collection<int, Payment> $payments
 * @property-read Payment|null $latestPayment
 * @property-read Payment|null $successfulPayment
 * @property-read Collection<int, VehicleLocation> $locations
 * @property-read Collection<int, HandoverPhoto> $handoverPhotos
 * @property-read Collection<int, SafetyAlert> $safetyAlerts
 * @property-read Review|null $review
 * @property-read User|null $payoutReleasedBy
 * @property-read User|null $refundedBy
 */
#[Fillable([
    'pickup_at', 'return_at', 'pickup_location', 'destination', 'destination_latitude', 'destination_longitude', 'destination_km',
    'daily_rate', 'days', 'subtotal', 'out_of_area_fee', 'service_fee', 'total', 'renter_notes',
])]
class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory;

    /**
     * Statuses a booking only reaches once its payment has been validated.
     *
     * @var array<int, BookingStatus>
     */
    public const array PAID = [BookingStatus::Confirmed, BookingStatus::Ongoing, BookingStatus::Completed];

    /**
     * Bootstrap the model and its traits.
     */
    protected static function booted(): void
    {
        static::creating(function (Booking $booking): void {
            $booking->reference ??= static::newReference();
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
            'pickup_at' => 'datetime',
            'return_at' => 'datetime',
            'daily_rate' => 'integer',
            'days' => 'integer',
            'destination_latitude' => 'float',
            'destination_longitude' => 'float',
            'destination_km' => 'float',
            'subtotal' => 'integer',
            'out_of_area_fee' => 'integer',
            'left_area_at' => 'datetime',
            'farthest_km' => 'float',
            'excess_distance_fee' => 'integer',
            'excess_fee_settled_at' => 'datetime',
            'service_fee' => 'integer',
            'total' => 'integer',
            'status' => BookingStatus::class,
            'approved_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'payment_due_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'pickup_odometer' => 'integer',
            'pickup_fuel' => FuelLevel::class,
            'returned_at' => 'datetime',
            'return_odometer' => 'integer',
            'return_fuel' => FuelLevel::class,
            'cancelled_at' => 'datetime',
            'renter_confirmed_pickup_at' => 'datetime',
            'renter_returned_at' => 'datetime',
            'payout_released_at' => 'datetime',
            'refund_requested_at' => 'datetime',
            'refund_request_type' => RefundRequestType::class,
            'refund_request_declined_at' => 'datetime',
            'refund_company_responded_at' => 'datetime',
            'refunded_at' => 'datetime',
            'refund_sent_at' => 'datetime',
        ];
    }

    /**
     * Use the public reference in URLs instead of the sequential ID.
     */
    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    /**
     * The renter who requested the booking.
     *
     * @return BelongsTo<User, $this>
     */
    public function renter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'renter_id');
    }

    /**
     * The rental company of the booked vehicle.
     *
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_id');
    }

    /**
     * The booked vehicle.
     *
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /**
     * The version of the rental terms the renter accepted.
     *
     * @return BelongsTo<TermsVersion, $this>
     */
    public function termsVersion(): BelongsTo
    {
        return $this->belongsTo(TermsVersion::class);
    }

    /**
     * The rental contract generated for the booking.
     *
     * @return HasOne<RentalContract, $this>
     */
    public function contract(): HasOne
    {
        return $this->hasOne(RentalContract::class);
    }

    /**
     * Every payment attempt for the booking.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * The most recent payment attempt.
     *
     * @return HasOne<Payment, $this>
     */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    /**
     * The payment that confirmed the booking, if any.
     *
     * @return HasOne<Payment, $this>
     */
    public function successfulPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->ofMany(['paid_at' => 'max'], fn ($query) => $query->where('status', PaymentStatus::Paid));
    }

    /**
     * The renter's calls for help during the trip, newest first.
     *
     * @return HasMany<SafetyAlert, $this>
     */
    public function safetyAlerts(): HasMany
    {
        return $this->hasMany(SafetyAlert::class)->latest('id');
    }

    /**
     * Photos of the vehicle's condition at pickup and return, oldest first.
     *
     * @return HasMany<HandoverPhoto, $this>
     */
    public function handoverPhotos(): HasMany
    {
        return $this->hasMany(HandoverPhoto::class)->orderBy('id');
    }

    /**
     * The GPS fixes recorded while the vehicle was out on this rental, oldest first.
     *
     * @return HasMany<VehicleLocation, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(VehicleLocation::class)->orderBy('recorded_at');
    }

    /**
     * The renter's review of the rental.
     *
     * @return HasOne<Review, $this>
     */
    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /**
     * The administrator who released the rental company's payout.
     *
     * @return BelongsTo<User, $this>
     */
    public function payoutReleasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payout_released_by');
    }

    /**
     * The administrator who refunded the renter.
     *
     * @return BelongsTo<User, $this>
     */
    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    /**
     * Where the rental company's share stands, or null when there is nothing to
     * pay out (not paid yet, or cancelled). Confirmed, Ongoing, and Completed
     * bookings have always been paid: only a validated payment confirms one.
     * A refunded booking stays Refunded even after it is cancelled.
     */
    public function payoutStatus(): ?PayoutStatus
    {
        return match (true) {
            $this->refunded_at !== null => PayoutStatus::Refunded,
            $this->payout_released_at !== null => PayoutStatus::Released,
            ! in_array($this->status, self::PAID, true) => null,
            $this->hasOpenRefundRequest() => PayoutStatus::Disputed,
            $this->renter_confirmed_pickup_at !== null => PayoutStatus::Ready,
            default => PayoutStatus::Held,
        };
    }

    /**
     * Where the renter wants their refund sent, once they said.
     */
    public function refundAccount(): ?TransferAccount
    {
        return TransferAccount::fromParts($this->refund_method, $this->refund_account_name, $this->refund_account_number, $this->refund_bank_name);
    }

    /**
     * Record where the renter wants their refund sent.
     */
    public function setRefundAccount(TransferAccount $account): void
    {
        $this->forceFill([
            'refund_method' => $account->method->value,
            'refund_account_name' => $account->accountName,
            'refund_account_number' => $account->accountNumber,
            'refund_bank_name' => $account->bankName,
        ]);
    }

    /**
     * Whether an administrator decided to refund the renter but has not sent it yet.
     */
    public function refundAwaitingTransfer(): bool
    {
        return $this->refunded_at !== null && $this->refund_sent_at === null;
    }

    /**
     * Whether the renter asked for a refund and an administrator has not decided yet.
     */
    public function hasOpenRefundRequest(): bool
    {
        return $this->refund_requested_at !== null
            && $this->refund_request_declined_at === null
            && $this->refunded_at === null;
    }

    /**
     * Whether the renter has confirmed in CarHub that they have the vehicle.
     */
    public function renterConfirmedPickup(): bool
    {
        return $this->renter_confirmed_pickup_at !== null;
    }

    /**
     * Whether the renter should have the vehicle by now (the handover is recorded,
     * or the pickup time has come) but has not confirmed it yet. This is when
     * renters are prompted and administrators can remind them.
     */
    public function awaitingRenterConfirmation(): bool
    {
        return $this->payoutStatus() === PayoutStatus::Held
            && (in_array($this->status, [BookingStatus::Ongoing, BookingStatus::Completed], true) || $this->pickup_at->lte(now()));
    }

    /**
     * Only bookings whose renter should have the vehicle by now but has not confirmed it.
     *
     * @param  Builder<Booking>  $query
     */
    public function scopeAwaitingRenterConfirmation(Builder $query): void
    {
        $query->whereNull('renter_confirmed_pickup_at')
            ->whereNull('payout_released_at')
            ->whereNull('refunded_at')
            ->withoutOpenRefundRequest()
            ->where(fn (Builder $query) => $query
                ->whereIn('status', [BookingStatus::Ongoing, BookingStatus::Completed])
                ->orWhere(fn (Builder $query) => $query->where('status', BookingStatus::Confirmed)->where('pickup_at', '<=', now())));
    }

    /**
     * Only bookings whose payout is at the given stage.
     *
     * @param  Builder<Booking>  $query
     */
    public function scopeWithPayoutStatus(Builder $query, PayoutStatus $status): void
    {
        match ($status) {
            PayoutStatus::Refunded => $query->whereNotNull('refunded_at'),
            PayoutStatus::Released => $query->whereNotNull('payout_released_at')->whereNull('refunded_at'),
            PayoutStatus::Disputed => $this->scopeStillHeld($query)->whereNotNull('refund_requested_at')->whereNull('refund_request_declined_at'),
            PayoutStatus::Ready => $this->scopeStillHeld($query)->withoutOpenRefundRequest()->whereNotNull('renter_confirmed_pickup_at'),
            PayoutStatus::Held => $this->scopeStillHeld($query)->withoutOpenRefundRequest()->whereNull('renter_confirmed_pickup_at'),
        };
    }

    /**
     * Only paid bookings whose money CarHub still holds: neither released nor refunded.
     *
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    public function scopeStillHeld(Builder $query): Builder
    {
        return $query->whereIn('status', self::PAID)->whereNull('payout_released_at')->whereNull('refunded_at');
    }

    /**
     * Only bookings without a refund request waiting for an administrator.
     *
     * @param  Builder<Booking>  $query
     */
    public function scopeWithoutOpenRefundRequest(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('refund_requested_at')->orWhereNotNull('refund_request_declined_at'));
    }

    /**
     * Whether the vehicle came back later than agreed, beyond the grace period.
     */
    public function wasReturnedLate(): bool
    {
        return $this->returned_at !== null
            && $this->returned_at->gt($this->return_at->addMinutes((int) config('carhub.handover.late_grace_minutes')));
    }

    /**
     * The distance driven during the rental, from the handover odometer readings.
     */
    public function distanceDriven(): ?int
    {
        return $this->pickup_odometer !== null && $this->return_odometer !== null
            ? $this->return_odometer - $this->pickup_odometer
            : null;
    }

    /**
     * The rent alone, before any out-of-area fee.
     */
    public function rentSubtotal(): int
    {
        return $this->subtotal - $this->out_of_area_fee;
    }

    /**
     * How far from the pickup point the renter has paid to take the vehicle: the
     * free travel area, or the destination when it lies beyond it. Null when the
     * rental company sets no limit or the vehicle has no pickup pin.
     */
    public function paidReachKm(): ?float
    {
        $vehicle = $this->vehicle;

        if (! $vehicle->hasTravelLimit() || $vehicle->latitude === null || $vehicle->longitude === null) {
            return null;
        }

        return max((float) $vehicle->travel_radius_km, $this->destination_km ?? 0.0);
    }

    /**
     * How far from the pickup point the tracker may place the vehicle before it
     * counts as out of the agreed area, with leeway for GPS drift and winding roads.
     */
    public function allowedReachKm(): ?float
    {
        $paidReach = $this->paidReachKm();

        return $paidReach === null ? null : $paidReach + (float) config('carhub.travel.gps_tolerance_km');
    }

    /**
     * How far the given position is from the vehicle's pickup point, when it has one.
     */
    public function distanceFromPickupKm(float $latitude, float $longitude): ?float
    {
        $vehicle = $this->vehicle;

        return $vehicle->latitude === null || $vehicle->longitude === null
            ? null
            : Geo::distanceInKm($vehicle->latitude, $vehicle->longitude, $latitude, $longitude);
    }

    /**
     * What going the given distance from the pickup point costs beyond what the
     * renter paid for: each whole kilometre past the allowed reach, there and back.
     */
    public function excessFeeFor(?float $farthestKm): int
    {
        $allowedReach = $this->allowedReachKm();

        if ($allowedReach === null || $farthestKm === null || $farthestKm <= $allowedReach) {
            return 0;
        }

        return (int) ceil($farthestKm - $this->paidReachKm()) * 2 * $this->vehicle->out_of_area_rate_per_km;
    }

    /**
     * Whether the renter still owes the rental company for going beyond the agreed area.
     */
    public function owesExcessDistanceFee(): bool
    {
        return $this->excess_distance_fee > 0 && $this->excess_fee_settled_at === null;
    }

    /**
     * The total owed for the booking, in centavos as payment gateways expect.
     */
    public function totalInCentavos(): int
    {
        return $this->total * 100;
    }

    /**
     * Every status the booking has passed through, oldest first.
     *
     * @return HasMany<BookingStatusChange, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(BookingStatusChange::class)->oldest('id');
    }

    /**
     * Only bookings that hold their vehicle for the booked window.
     *
     * @param  Builder<Booking>  $query
     */
    public function scopeHoldingVehicle(Builder $query): void
    {
        $query->whereIn('status', BookingStatus::holding());
    }

    /**
     * Only bookings whose window overlaps the given one. Windows that merely
     * touch — one ends as the next begins — do not overlap.
     *
     * @param  Builder<Booking>  $query
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): void
    {
        $query->where('pickup_at', '<', $to)->where('return_at', '>', $from);
    }

    /**
     * Whether the renter has accepted the rental terms for this booking.
     */
    public function hasAcceptedTerms(): bool
    {
        return $this->terms_accepted_at !== null;
    }

    /**
     * Whether the renter can still work through checkout for this booking.
     */
    public function isInCheckout(): bool
    {
        return in_array($this->status, [BookingStatus::Requested, BookingStatus::Approved], true);
    }

    /**
     * Whether the renter may still cancel without a payment having been taken.
     * Not while CarHub checks a QR payment they sent: that money may have arrived.
     */
    public function isCancellableByRenter(): bool
    {
        return in_array($this->status, [BookingStatus::Requested, BookingStatus::Approved, BookingStatus::AwaitingPayment], true)
            && ! $this->hasPaymentAwaitingReview();
    }

    /**
     * Whether the renter sent a QR payment that no administrator has checked yet.
     */
    public function hasPaymentAwaitingReview(): bool
    {
        return $this->status === BookingStatus::AwaitingPayment && $this->payments()->awaitingReview()->exists();
    }

    /**
     * Generate an unused, human-friendly booking reference such as BK-7Q2M9XKD.
     */
    public static function newReference(): string
    {
        do {
            $reference = 'BK-'.Str::upper(Str::random(8));
        } while (static::where('reference', $reference)->exists());

        return $reference;
    }
}
