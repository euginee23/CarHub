<?php

namespace App\Actions\Payments;

use App\Actions\Bookings\TransitionBooking;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\BookingRefunded;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundRenter
{
    public function __construct(protected TransitionBooking $transitions) {}

    /**
     * Settle a dispute between renter and rental company (the wrong vehicle, a
     * broken one) by giving the renter their money back instead of paying the
     * company. Only money CarHub still holds can be refunded, and never once
     * the renter has confirmed they have the car. The payment is marked
     * "refund due": an administrator then sends it to the GCash, Maya or bank
     * account the renter gave and records it with RecordRefundSent. A booking
     * whose vehicle was never handed over is cancelled so the vehicle is free
     * again.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $administrator, string $reason): Booking
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can refund renters.'));
        }

        $status = $booking->payoutStatus();

        if ($booking->renter_confirmed_pickup_at !== null && $status !== PayoutStatus::Refunded) {
            throw ValidationException::withMessages(['refund' => __('The renter confirmed they have the car, so this booking can no longer be refunded.')]);
        }

        if (! in_array($status, [PayoutStatus::Held, PayoutStatus::Disputed], true)) {
            throw ValidationException::withMessages(['refund' => match ($status) {
                PayoutStatus::Released => __('This payment was already released to the rental company, so CarHub no longer holds it.'),
                PayoutStatus::Refunded => __('The renter was already refunded.'),
                default => __('This booking has no payment to refund.'),
            }]);
        }

        $payment = $booking->successfulPayment()->first();

        if ($payment === null) {
            throw ValidationException::withMessages(['refund' => __('This booking has no payment to refund.')]);
        }

        $reason = trim($reason);

        DB::transaction(function () use ($booking, $administrator, $reason, $payment): void {
            $booking->forceFill([
                'refunded_at' => now(),
                'refunded_by' => $administrator->id,
                'refund_reason' => $reason,
            ])->save();

            $payment->forceFill([
                'status' => PaymentStatus::RefundDue,
                'failure_reason' => __('Refund for a dispute: :reason', ['reason' => $reason]),
            ])->save();

            if ($booking->status === BookingStatus::Confirmed) {
                $this->transitions->handle($booking, BookingStatus::Cancelled, $administrator, __('Refunded by CarHub: :reason', ['reason' => $reason]), [
                    'cancelled_at' => now(),
                    'cancelled_by' => $administrator->id,
                    'cancellation_reason' => $reason,
                ]);
            }
        });

        ActivityLogger::record('payout.refunded', __('Booking :reference refunded to :renter (₱:total) instead of paying :company.', [
            'reference' => $booking->reference,
            'renter' => $booking->renter->name,
            'total' => number_format($booking->total),
            'company' => $booking->company->displayName(),
        ]), $booking, ['reason' => $reason, 'payment' => $payment->reference], $administrator);

        $booking->renter->notify(new BookingRefunded($booking));
        $booking->company->notify(new BookingRefunded($booking));

        return $booking;
    }
}
