<?php

namespace App\Actions\Payments;

use App\Enums\PayoutStatus;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\PayoutUpdated;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class ReleasePayout
{
    /**
     * Record that an administrator released the rental company's share of a
     * paid booking. The money itself is sent outside CarHub (GCash, bank
     * transfer); this keeps CarHub's records in step and tells the company.
     * It is only allowed once the renter has confirmed they have the vehicle.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $administrator, ?string $reference = null): Booking
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can release payouts.'));
        }

        $status = $booking->payoutStatus();

        if ($status !== PayoutStatus::Ready) {
            throw ValidationException::withMessages(['payout' => match ($status) {
                PayoutStatus::Held => __('The renter has not confirmed they have the vehicle yet, so the payment stays held.'),
                PayoutStatus::Disputed => __('The renter asked for a refund. Refund them or decline the request first.'),
                PayoutStatus::Released => __('This payout was already released.'),
                PayoutStatus::Refunded => __('This booking was refunded to the renter, so there is nothing to release.'),
                default => __('This booking has no payment to release.'),
            }]);
        }

        $reference = filled($reference) ? trim($reference) : null;

        $booking->forceFill([
            'payout_released_at' => now(),
            'payout_released_by' => $administrator->id,
            'payout_reference' => $reference,
        ])->save();

        ActivityLogger::record('payout.released', __('Payout of ₱:amount for booking :reference released to :company.', [
            'amount' => number_format($booking->subtotal),
            'reference' => $booking->reference,
            'company' => $booking->company->displayName(),
        ]), $booking, array_filter(['transfer_reference' => $reference]), $administrator);

        $booking->company->notify(new PayoutUpdated($booking, PayoutStatus::Released));

        return $booking;
    }
}
