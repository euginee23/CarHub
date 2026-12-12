<?php

namespace App\Actions\Vehicles;

use App\Enums\DocumentStatus;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\VehicleRegistrationReviewed;
use App\Support\ActivityLogger;
use Illuminate\Validation\ValidationException;

/**
 * Check a vehicle's LTO registration by hand, since there is no LTO API to ask:
 * the administrator compares the uploaded OR/CR with the plate number, vehicle,
 * and rental company, and that it is still valid. Listing never waits for this;
 * renters see "Registration verified" once it is done.
 */
class ReviewVehicleRegistration
{
    /**
     * The OR/CR matches the listing.
     *
     * @throws ValidationException
     */
    public function verify(Vehicle $vehicle, User $administrator): void
    {
        $this->review($vehicle, $administrator, DocumentStatus::Approved);
    }

    /**
     * The OR/CR is unreadable, expired, or for another vehicle or owner.
     *
     * @throws ValidationException
     */
    public function reject(Vehicle $vehicle, User $administrator, string $reason): void
    {
        $this->review($vehicle, $administrator, DocumentStatus::Rejected, $reason);
    }

    /**
     * Record the decision on the newest OR/CR and tell the rental company.
     *
     * @throws ValidationException
     */
    protected function review(Vehicle $vehicle, User $administrator, DocumentStatus $decision, ?string $reason = null): void
    {
        $document = $vehicle->latestRegistration;

        if ($document === null || $document->status !== DocumentStatus::Pending) {
            throw ValidationException::withMessages(['registration' => __('There is no OR/CR waiting to be checked for this vehicle.')]);
        }

        $document->forceFill([
            'status' => $decision,
            'reviewed_by' => $administrator->id,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
        ])->save();

        ActivityLogger::record(
            'vehicle.registration_'.$decision->value,
            __('OR/CR of the :vehicle (:plate) :decision.', ['vehicle' => $vehicle->name, 'plate' => $vehicle->plate_number, 'decision' => mb_strtolower($decision->label())]),
            $vehicle,
            array_filter(['reason' => $reason]),
            $administrator,
        );

        $vehicle->company->notify(new VehicleRegistrationReviewed($vehicle, $document));
    }
}
