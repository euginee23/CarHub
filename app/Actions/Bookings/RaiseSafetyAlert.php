<?php

namespace App\Actions\Bookings;

use App\Enums\SafetyAlertKind;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\SafetyAlert;
use App\Models\User;
use App\Notifications\SafetyAlertRaised;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class RaiseSafetyAlert
{
    /**
     * Fewest minutes between two alerts from the same trip, so a nervous double
     * tap does not page everyone twice.
     */
    public const int COOLDOWN_MINUTES = 2;

    /**
     * Record the renter's call for help and tell the rental company and every
     * administrator at once, with where the renter is. The renter's phone gives
     * the position when they allow it; otherwise the vehicle's tracker does.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $renter, SafetyAlertKind $kind, ?string $message = null, ?float $latitude = null, ?float $longitude = null): SafetyAlert
    {
        if (! Gate::forUser($renter)->allows('raiseSafetyAlert', $booking)) {
            throw ValidationException::withMessages(['safety' => __('Help requests are for trips that are paid for and not yet over.')]);
        }

        $recent = $booking->safetyAlerts()->where('created_at', '>', now()->subMinutes(self::COOLDOWN_MINUTES))->exists();

        if ($recent) {
            throw ValidationException::withMessages(['safety' => __('Your request was already sent. The rental company and CarHub have been alerted.')]);
        }

        [$latitude, $longitude, $source] = $this->position($booking, $latitude, $longitude);

        $alert = new SafetyAlert([
            'kind' => $kind,
            'message' => $message,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'location_source' => $source,
        ]);
        $alert->booking()->associate($booking);
        $alert->user()->associate($renter);
        $alert->save();

        ActivityLogger::record(
            'booking.safety_alert',
            __(':renter asked for help (:kind) on booking :reference', ['renter' => $renter->name, 'kind' => mb_strtolower($kind->label()), 'reference' => $booking->reference]),
            $booking,
            ['kind' => $kind->value, 'alert_id' => $alert->id],
            $renter,
        );

        $booking->company->notify(new SafetyAlertRaised($alert));
        Notification::send(User::where('role', UserRole::Admin)->get(), new SafetyAlertRaised($alert));

        return $alert;
    }

    /**
     * The best position available: the renter's phone, else the vehicle's tracker.
     *
     * @return array{0: float|null, 1: float|null, 2: string|null}
     */
    protected function position(Booking $booking, ?float $latitude, ?float $longitude): array
    {
        if ($latitude !== null && $longitude !== null && abs($latitude) <= 90 && abs($longitude) <= 180) {
            return [round($latitude, 7), round($longitude, 7), SafetyAlert::SOURCE_PHONE];
        }

        $tracker = $booking->vehicle->gpsDevice;

        if ($tracker?->last_latitude !== null && $tracker->last_longitude !== null) {
            return [$tracker->last_latitude, $tracker->last_longitude, SafetyAlert::SOURCE_TRACKER];
        }

        return [null, null, null];
    }
}
