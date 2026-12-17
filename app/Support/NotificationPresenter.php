<?php

namespace App\Support;

use App\Enums\ApplicationStatus;
use App\Enums\BookingStatus;
use App\Enums\DocumentStatus;
use App\Enums\PayoutStatus;
use App\Enums\TrackerRequestStatus;
use App\Models\Booking;
use App\Models\TrackerRequest;
use App\Models\User;
use App\Notifications\BookingRefunded;
use App\Notifications\BookingRequested;
use App\Notifications\BookingStatusUpdated;
use App\Notifications\CompanyApplicationReviewed;
use App\Notifications\IdentityDocumentReviewed;
use App\Notifications\IdentityVerified;
use App\Notifications\ManualPaymentRejected;
use App\Notifications\ManualPaymentSubmitted;
use App\Notifications\PayoutUpdated;
use App\Notifications\RefundRequestDeclined;
use App\Notifications\RefundRequested;
use App\Notifications\RefundSent;
use App\Notifications\SafetyAlertRaised;
use App\Notifications\TrackerRequestAnswered;
use App\Notifications\TrackersRequested;
use App\Notifications\VehicleLeftTravelArea;
use App\Notifications\VehicleReceiptReminder;
use App\Notifications\VehicleRegistrationReviewed;
use App\Notifications\VehicleReturnedByRenter;
use App\Notifications\VehicleTakenDown;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * Turns a stored notification into what the bell shows: an icon and colour, a short
 * status chip, a plain "what to do" button, and where tapping it takes the user now.
 * The destination follows the booking as it stands today, so an approval opens
 * checkout while there is still something to do there, and an answered request
 * stops asking for an answer.
 */
class NotificationPresenter
{
    /**
     * Present several notifications, loading the bookings they mention in one query.
     *
     * @param  Collection<int, DatabaseNotification>  $notifications
     * @return array<string, array{icon: string, tone: string, chip: string|null, action: string, url: string}>
     */
    public static function presentAll(Collection $notifications, User $user): array
    {
        $references = $notifications->map(fn (DatabaseNotification $notification) => $notification->data['booking'] ?? null)->filter()->unique()->values();

        $bookings = $references->isEmpty()
            ? collect()
            : Booking::whereIn('reference', $references)
                ->where(fn ($query) => $query->where('renter_id', $user->id)->orWhere('company_id', $user->id))
                ->get()
                ->keyBy('reference');

        return $notifications->mapWithKeys(fn (DatabaseNotification $notification) => [
            $notification->id => self::present($notification, $user, $bookings->get($notification->data['booking'] ?? '')),
        ])->all();
    }

    /**
     * Present one notification.
     *
     * @return array{icon: string, tone: string, chip: string|null, action: string, url: string}
     */
    public static function present(DatabaseNotification $notification, User $user, ?Booking $booking = null): array
    {
        $data = $notification->data;
        $fallback = self::entry(icon: 'bell', action: __('Open'), url: $data['url'] ?? route('dashboard'));

        return match ($notification->type) {
            BookingRequested::class => self::bookingRequest($booking, $fallback),
            BookingStatusUpdated::class => self::bookingUpdate(BookingStatus::tryFrom($data['status'] ?? ''), $user, $booking, $fallback),
            IdentityDocumentReviewed::class => self::identityReview(($data['status'] ?? '') === DocumentStatus::Approved->value, $user),
            IdentityVerified::class => self::identityReview(true, $user),
            CompanyApplicationReviewed::class => self::companyReview(($data['status'] ?? '') === ApplicationStatus::Approved->value, $user),
            VehicleReturnedByRenter::class => $booking?->status === BookingStatus::Ongoing
                ? self::entry(icon: 'key', tone: 'amber', chip: __('Action needed'), action: __('Record the return'), url: $fallback['url'])
                : self::entry(icon: 'key', action: __('See booking'), url: $fallback['url']),
            VehicleRegistrationReviewed::class => ($data['status'] ?? '') === DocumentStatus::Approved->value
                ? self::entry(icon: 'check-badge', tone: 'emerald', action: __('See the listing'), url: $fallback['url'])
                : self::entry(icon: 'exclamation-triangle', tone: 'red', chip: __('Action needed'), action: __('Upload a new OR/CR'), url: $fallback['url']),
            SafetyAlertRaised::class => self::entry(icon: 'lifebuoy', tone: 'red', chip: __('Help needed'), action: __('Open the booking'), url: $fallback['url']),
            VehicleLeftTravelArea::class => self::entry(icon: 'map', tone: 'amber', chip: __('Out of area'), action: __('See the trip'), url: $fallback['url']),
            VehicleTakenDown::class => self::entry(icon: 'exclamation-triangle', tone: 'red', chip: __('Action needed'), action: __('Fix the listing'), url: $fallback['url']),
            PayoutUpdated::class => self::payout(PayoutStatus::tryFrom($data['payout'] ?? ''), $user, $booking, $fallback),
            BookingRefunded::class => $user->id === $booking?->renter_id && $booking->refundAwaitingTransfer() && $booking->refundAccount() === null
                ? self::entry(icon: 'arrow-uturn-left', tone: 'amber', chip: __('Action needed'), action: __('Say where to send it'), url: $fallback['url'])
                : self::entry(icon: 'arrow-uturn-left', tone: 'red', chip: __('Refunded'), action: __('See details'), url: $fallback['url']),
            RefundRequested::class => $user->isAdmin()
                ? self::entry(icon: 'exclamation-triangle', tone: 'amber', chip: __('Action needed'), action: __('Refund or decline'), url: $fallback['url'])
                : self::entry(icon: 'exclamation-triangle', tone: 'amber', chip: __('Payout on hold'), action: __('See booking'), url: $fallback['url']),
            ManualPaymentSubmitted::class => self::entry(icon: 'qr-code', tone: 'amber', chip: __('Action needed'), action: __('Check the payment'), url: $fallback['url']),
            ManualPaymentRejected::class => $booking?->status === BookingStatus::AwaitingPayment
                ? self::entry(icon: 'exclamation-triangle', tone: 'red', chip: __('Action needed'), action: __('Try again'), url: $fallback['url'])
                : self::entry(icon: 'exclamation-triangle', action: __('See booking'), url: $fallback['url']),
            RefundRequestDeclined::class => self::entry(icon: 'arrow-uturn-left', tone: 'zinc', action: __('See details'), url: $fallback['url']),
            RefundSent::class => self::entry(icon: 'check-circle', tone: 'emerald', chip: __('Refund sent'), action: __('See the reference'), url: $fallback['url']),
            VehicleReceiptReminder::class => $booking?->awaitingRenterConfirmation()
                ? self::entry(icon: 'key', tone: 'amber', chip: __('Action needed'), action: __('Confirm you have the car'), url: $fallback['url'])
                : self::entry(icon: 'key', action: __('See your trip'), url: $fallback['url']),
            TrackersRequested::class => self::trackerRequestIsPending($data['tracker_request'] ?? null)
                ? self::entry(icon: 'signal', tone: 'amber', chip: __('Action needed'), action: __('Approve or decline'), url: $fallback['url'])
                : self::entry(icon: 'signal', tone: 'zinc', chip: __('Answered'), action: __('See trackers'), url: $fallback['url']),
            TrackerRequestAnswered::class => ($data['status'] ?? '') === TrackerRequestStatus::Approved->value
                ? self::entry(icon: 'signal', tone: 'emerald', chip: __('Approved'), action: __('See your trackers'), url: $fallback['url'])
                : self::entry(icon: 'signal', tone: 'red', chip: __('Declined'), action: __('See why'), url: $fallback['url']),
            default => $fallback,
        };
    }

    /**
     * A new request for the rental company: answer it, or look back at it once answered.
     *
     * @param  array{icon: string, tone: string, chip: string|null, action: string, url: string}  $fallback
     * @return array{icon: string, tone: string, chip: string|null, action: string, url: string}
     */
    protected static function bookingRequest(?Booking $booking, array $fallback): array
    {
        if ($booking === null) {
            return self::entry(icon: 'inbox-arrow-down', action: __('See booking'), url: $fallback['url']);
        }

        $url = route('company.bookings.show', $booking);

        return $booking->status === BookingStatus::Requested
            ? self::entry(icon: 'inbox-arrow-down', tone: 'amber', chip: __('Needs your answer'), action: __('Review and answer'), url: $url)
            : self::entry(icon: 'inbox-arrow-down', tone: 'zinc', chip: $booking->status->label(), action: __('See booking'), url: $url);
    }

    /**
     * A booking moved on: the rental company goes to its booking page, the renter to
     * checkout while there is something to finish there, otherwise to the trip.
     *
     * @param  array{icon: string, tone: string, chip: string|null, action: string, url: string}  $fallback
     * @return array{icon: string, tone: string, chip: string|null, action: string, url: string}
     */
    protected static function bookingUpdate(?BookingStatus $status, User $user, ?Booking $booking, array $fallback): array
    {
        if ($booking !== null && $booking->company_id === $user->id) {
            $url = route('company.bookings.show', $booking);

            return match ($status) {
                BookingStatus::Confirmed => self::entry(icon: 'banknotes', tone: 'emerald', chip: __('Paid · held by CarHub'), action: __('See handover details'), url: $url),
                BookingStatus::Ongoing => self::entry(icon: 'key', action: __('See the rental'), url: $url),
                BookingStatus::Completed => self::entry(icon: 'check-circle', tone: 'emerald', action: __('See booking'), url: $url),
                BookingStatus::Cancelled, BookingStatus::Expired => self::entry(icon: 'x-circle', tone: 'zinc', action: __('See booking'), url: $url),
                default => self::entry(icon: $fallback['icon'], action: __('See booking'), url: $url),
            };
        }

        $tripUrl = $booking ? route('trips.show', $booking) : $fallback['url'];
        $stillCheckingOut = $booking && in_array($booking->status, [BookingStatus::Approved, BookingStatus::AwaitingPayment], true);

        return match ($status) {
            BookingStatus::Approved => $stillCheckingOut
                ? self::entry(icon: 'check-badge', tone: 'emerald', chip: __('Action needed'), action: __('Continue to checkout'), url: route('trips.checkout', $booking))
                : self::entry(icon: 'check-badge', tone: 'emerald', action: __('See your trip'), url: $tripUrl),
            BookingStatus::Declined => self::entry(icon: 'x-circle', tone: 'red', action: __('See why'), url: $tripUrl),
            BookingStatus::Confirmed => self::entry(icon: 'check-circle', tone: 'emerald', chip: __('Paid'), action: __('See pickup details'), url: $tripUrl),
            BookingStatus::Ongoing => $booking?->awaitingRenterConfirmation()
                ? self::entry(icon: 'key', tone: 'amber', chip: __('Action needed'), action: __('Confirm you have the car'), url: $tripUrl)
                : self::entry(icon: 'key', action: __('See your trip'), url: $tripUrl),
            BookingStatus::Completed => self::entry(icon: 'star', tone: 'amber', action: __('Leave a rating'), url: $tripUrl),
            BookingStatus::Cancelled, BookingStatus::Expired => self::entry(icon: 'x-circle', tone: 'zinc', action: __('See details'), url: $tripUrl),
            default => self::entry(icon: $fallback['icon'], action: __('See your trip'), url: $tripUrl),
        };
    }

    /**
     * The rental company's payout moved on. Administrators are asked to release a
     * ready payout until someone has; the company just sees where its money is.
     *
     * @param  array{icon: string, tone: string, chip: string|null, action: string, url: string}  $fallback
     * @return array{icon: string, tone: string, chip: string|null, action: string, url: string}
     */
    protected static function payout(?PayoutStatus $status, User $user, ?Booking $booking, array $fallback): array
    {
        if ($user->isAdmin()) {
            return self::entry(icon: 'banknotes', tone: 'amber', chip: __('Action needed'), action: __('Release the payout'), url: $fallback['url']);
        }

        $url = $booking ? route('company.bookings.show', $booking) : $fallback['url'];

        return $status === PayoutStatus::Released
            ? self::entry(icon: 'banknotes', tone: 'emerald', chip: __('Paid out'), action: __('See booking'), url: $url)
            : self::entry(icon: 'banknotes', action: __('See booking'), url: $url);
    }

    /**
     * An ID was checked: once both are approved the renter can go find a car;
     * a rejected one needs replacing.
     *
     * @return array{icon: string, tone: string, chip: string|null, action: string, url: string}
     */
    protected static function identityReview(bool $approved, User $user): array
    {
        if (! $approved) {
            return self::entry(icon: 'identification', tone: 'red', chip: __('Action needed'), action: __('Upload a new ID'), url: route('identity.edit'));
        }

        return $user->hasVerifiedIdentity()
            ? self::entry(icon: 'identification', tone: 'emerald', chip: __('You’re verified'), action: __('Find a car to rent'), url: route('vehicles.index'))
            : self::entry(icon: 'identification', tone: 'emerald', action: __('See your IDs'), url: route('identity.edit'));
    }

    /**
     * The rental company application was decided: list a vehicle, or fix and resubmit.
     *
     * @return array{icon: string, tone: string, chip: string|null, action: string, url: string}
     */
    protected static function companyReview(bool $approved, User $user): array
    {
        if (! $approved) {
            return self::entry(icon: 'building-storefront', tone: 'red', chip: __('Action needed'), action: __('Fix and resubmit'), url: route('company.apply'));
        }

        return $user->vehicles()->exists()
            ? self::entry(icon: 'building-storefront', tone: 'emerald', action: __('See your vehicles'), url: route('company.vehicles.index'))
            : self::entry(icon: 'building-storefront', tone: 'emerald', chip: __('Next step'), action: __('List your first vehicle'), url: route('company.vehicles.create'));
    }

    /**
     * Whether the tracker request a notification names still waits for an administrator.
     */
    protected static function trackerRequestIsPending(mixed $requestId): bool
    {
        return is_int($requestId) && TrackerRequest::pending()->whereKey($requestId)->exists();
    }

    /**
     * One entry as the bell shows it. Entries without a chip are informational.
     *
     * @return array{icon: string, tone: string, chip: string|null, action: string, url: string}
     */
    protected static function entry(string $icon, string $action, string $url, string $tone = 'brand', ?string $chip = null): array
    {
        return ['icon' => $icon, 'tone' => $tone, 'chip' => $chip, 'action' => $action, 'url' => $url];
    }
}
