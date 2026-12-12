<?php

namespace App\Actions\Bookings;

use App\Models\SafetyAlert;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Validation\ValidationException;

class ResolveSafetyAlert
{
    /**
     * The rental company or an administrator records that the renter got the
     * help they needed, and how.
     *
     * @throws ValidationException
     */
    public function handle(SafetyAlert $alert, User $resolver, ?string $note = null): SafetyAlert
    {
        if (! $resolver->isAdmin() && $resolver->id !== $alert->booking->company_id) {
            throw ValidationException::withMessages(['safety' => __('Only the rental company or CarHub can close a help request.')]);
        }

        if (! $alert->isOpen()) {
            throw ValidationException::withMessages(['safety' => __('This help request was already handled.')]);
        }

        $alert->forceFill([
            'resolved_at' => now(),
            'resolved_by' => $resolver->id,
            'resolution_note' => $note,
        ])->save();

        ActivityLogger::record(
            'booking.safety_alert_resolved',
            __('Marked the help request on booking :reference as handled', ['reference' => $alert->booking->reference]),
            $alert->booking,
            ['alert_id' => $alert->id],
            $resolver,
        );

        return $alert;
    }
}
