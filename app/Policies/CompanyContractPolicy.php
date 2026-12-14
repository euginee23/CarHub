<?php

namespace App\Policies;

use App\Models\Booking;
use App\Models\CompanyContract;
use App\Models\User;

class CompanyContractPolicy
{
    /**
     * The rental company and administrators may open its contract, and so may any
     * renter who has booked with that company (to read it before signing, and to
     * look back at what they agreed to).
     */
    public function view(User $user, CompanyContract $contract): bool
    {
        if ($user->isAdmin() || $contract->company_id === $user->id) {
            return true;
        }

        return Booking::where('company_id', $contract->company_id)->where('renter_id', $user->id)->exists();
    }
}
