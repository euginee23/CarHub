<?php

namespace App\Policies;

use App\Models\GpsDevice;
use App\Models\User;

/**
 * Admins see and give out every tracker; a verified rental company sees the
 * trackers given to it and fits them to its own vehicles.
 */
class GpsDevicePolicy
{
    /**
     * Determine whether the user can see the tracker and its live data.
     */
    public function view(User $user, GpsDevice $gpsDevice): bool
    {
        return $user->isAdmin() || $this->update($user, $gpsDevice);
    }

    /**
     * Determine whether the user can fit the tracker to a vehicle or take it off.
     */
    public function update(User $user, GpsDevice $gpsDevice): bool
    {
        return $user->isVerifiedCompany() && $gpsDevice->company_id === $user->id;
    }
}
