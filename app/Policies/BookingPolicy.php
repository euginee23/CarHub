<?php

namespace App\Policies;

use App\Enums\BookingStatus;
use App\Enums\PayoutStatus;
use App\Models\Booking;
use App\Models\User;

class BookingPolicy
{
    /**
     * The renter, the vehicle's rental company, and administrators can see a booking.
     */
    public function view(User $user, Booking $booking): bool
    {
        return $user->isAdmin() || $user->id === $booking->renter_id || $user->id === $booking->company_id;
    }

    /**
     * Only the vehicle's rental company answers booking requests and manages the handover.
     */
    public function manage(User $user, Booking $booking): bool
    {
        return $user->id === $booking->company_id;
    }

    /**
     * Only the renter works through checkout: terms, IDs, contract, and payment.
     */
    public function checkout(User $user, Booking $booking): bool
    {
        return $user->id === $booking->renter_id;
    }

    /**
     * The renter can cancel until payment has been taken.
     */
    public function cancel(User $user, Booking $booking): bool
    {
        return $user->id === $booking->renter_id && $booking->isCancellableByRenter();
    }

    /**
     * Live and recent tracking: the rental company and administrators can follow an ongoing
     * or recently completed rental; the renter only while they are on the trip.
     */
    public function track(User $user, Booking $booking): bool
    {
        if ($booking->status === BookingStatus::Ongoing) {
            return $this->view($user, $booking);
        }

        return $booking->status === BookingStatus::Completed
            && ($user->isAdmin() || $user->id === $booking->company_id);
    }

    /**
     * Once the booking is paid, the renter confirms they really have the vehicle.
     * They do not have to wait for the rental company to record the handover:
     * their word is what releases the payment CarHub is holding.
     */
    public function confirmReceipt(User $user, Booking $booking): bool
    {
        return $user->id === $booking->renter_id
            && in_array($booking->status, Booking::PAID, true)
            && ! $booking->renterConfirmedPickup()
            && $booking->payout_released_at === null
            && $booking->refunded_at === null
            && ! $booking->hasOpenRefundRequest();
    }

    /**
     * The renter can ask for a refund, once, while CarHub still holds their
     * payment: they did not get the car, or it is the wrong or a broken one.
     */
    public function requestRefund(User $user, Booking $booking): bool
    {
        return $user->id === $booking->renter_id
            && in_array($booking->payoutStatus(), [PayoutStatus::Held, PayoutStatus::Ready], true)
            && $booking->refund_requested_at === null;
    }

    /**
     * The renter rates a completed rental, once.
     */
    public function review(User $user, Booking $booking): bool
    {
        return $user->id === $booking->renter_id
            && $booking->status === BookingStatus::Completed
            && ! $booking->review()->exists();
    }
}
