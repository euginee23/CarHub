<?php

namespace App\Actions\Payments;

use App\Enums\PayoutStatus;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\RefundRequestDeclined;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class DeclineRefundRequest
{
    /**
     * An administrator looked into the renter's refund request and does not
     * grant it. The payout goes back to waiting on the renter's confirmation,
     * or to ready to release if they had already confirmed.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $administrator, string $note): Booking
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can decide refund requests.'));
        }

        if ($booking->payoutStatus() !== PayoutStatus::Disputed) {
            throw ValidationException::withMessages(['refund' => __('There is no open refund request on this booking.')]);
        }

        $booking->forceFill([
            'refund_request_declined_at' => now(),
            'refund_request_decline_note' => trim($note),
        ])->save();

        ActivityLogger::record('booking.refund_request_declined', __('Refund request on booking :reference declined.', [
            'reference' => $booking->reference,
        ]), $booking, ['note' => $booking->refund_request_decline_note], $administrator);

        $booking->renter->notify(new RefundRequestDeclined($booking));
        $booking->company->notify(new RefundRequestDeclined($booking));

        return $booking;
    }
}
