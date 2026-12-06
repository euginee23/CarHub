<?php

namespace App\Actions\Tracking;

use App\Models\GpsDevice;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ActivityLogger;
use Illuminate\Validation\ValidationException;

class AssignTracker
{
    /**
     * Give the tracker to a rental company, or take it back with null. A tracker
     * that changes hands comes off its vehicle, which belonged to the old company.
     *
     * @throws ValidationException when the account is not a verified rental company
     */
    public function toCompany(GpsDevice $device, ?User $company, User $administrator): GpsDevice
    {
        if ($company !== null && ! $company->isVerifiedCompany()) {
            throw ValidationException::withMessages(['company' => __('Trackers can only be given to verified rental companies.')]);
        }

        if ($device->company_id === $company?->id) {
            return $device;
        }

        $device->company()->associate($company);
        $device->vehicle()->dissociate();
        $device->save();

        ActivityLogger::record(
            $company ? 'tracker.assigned_to_company' : 'tracker.unassigned_from_company',
            $company
                ? __('Tracker :tracker given to :company.', ['tracker' => $device->displayName(), 'company' => $company->displayName()])
                : __('Tracker :tracker taken back from its rental company.', ['tracker' => $device->displayName()]),
            $device,
            actor: $administrator,
        );

        return $device;
    }

    /**
     * Fit the tracker to one of its company's vehicles, or take it off with null.
     *
     * @throws ValidationException when the vehicle is someone else's or already has a tracker
     */
    public function toVehicle(GpsDevice $device, ?Vehicle $vehicle, User $actor): GpsDevice
    {
        if ($vehicle !== null && ($device->company_id === null || $vehicle->company_id !== $device->company_id)) {
            throw ValidationException::withMessages(['vehicle' => __('Choose one of your own vehicles.')]);
        }

        if ($vehicle !== null && GpsDevice::where('vehicle_id', $vehicle->id)->whereKeyNot($device->id)->exists()) {
            throw ValidationException::withMessages(['vehicle' => __('The :vehicle already has a tracker. Take that one off first.', ['vehicle' => $vehicle->name])]);
        }

        if ($device->vehicle_id === $vehicle?->id) {
            return $device;
        }

        $previous = $device->vehicle;

        $device->vehicle()->associate($vehicle);
        $device->save();

        ActivityLogger::record(
            $vehicle ? 'tracker.fitted' : 'tracker.removed',
            $vehicle
                ? __('Tracker :tracker fitted to the :vehicle.', ['tracker' => $device->displayName(), 'vehicle' => $vehicle->name])
                : __('Tracker :tracker taken off the :vehicle.', ['tracker' => $device->displayName(), 'vehicle' => $previous->name ?? __('vehicle')]),
            $vehicle ?? $previous ?? $device,
            actor: $actor,
        );

        return $device;
    }
}
