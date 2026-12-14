<?php

namespace App\Actions\Bookings;

use App\Models\Booking;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\TransferAccount;
use Illuminate\Validation\ValidationException;

class SetRefundAccount
{
    /**
     * The renter says, or corrects, which GCash, Maya or bank account their
     * refund should go to. Possible while the refund request is open or the
     * refund is waiting to be sent, never after it was sent.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $renter, TransferAccount $account): Booking
    {
        if ($renter->id !== $booking->renter_id) {
            throw ValidationException::withMessages(['refundAccount' => __('Only the renter on the booking can say where the refund goes.')]);
        }

        if (! $booking->hasOpenRefundRequest() && ! $booking->refundAwaitingTransfer()) {
            throw ValidationException::withMessages(['refundAccount' => $booking->refund_sent_at !== null
                ? __('The refund was already sent, so the account can no longer be changed.')
                : __('There is no refund on this booking.')]);
        }

        $booking->setRefundAccount($account);
        $booking->save();

        ActivityLogger::record('booking.refund_account_set', __(':renter said where to send the refund for booking :reference.', [
            'renter' => $renter->name,
            'reference' => $booking->reference,
        ]), $booking, ['account' => $account->describe(masked: true)], $renter);

        return $booking;
    }
}
