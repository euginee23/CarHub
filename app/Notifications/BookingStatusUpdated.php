<?php

namespace App\Notifications;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BookingStatusUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Booking $booking, public BookingStatus $status)
    {
        //
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $content = $this->content($notifiable);

        $message = (new MailMessage)->subject($content['title']);

        foreach ($content['lines'] as $line) {
            $message->line($line);
        }

        return $message->action(__('View booking'), $content['url']);
    }

    /**
     * Get the array representation of the notification, shown in the app.
     *
     * @return array{title: string, body: string, url: string, booking: string, status: string}
     */
    public function toArray(object $notifiable): array
    {
        $content = $this->content($notifiable);

        return [
            'title' => $content['title'],
            'body' => $content['lines'][0],
            'url' => $content['url'],
            'booking' => $this->booking->reference,
            'status' => $this->status->value,
        ];
    }

    /**
     * What to tell this recipient about the change.
     *
     * @return array{title: string, lines: array<int, string>, url: string}
     */
    protected function content(object $notifiable): array
    {
        $isCompany = $notifiable instanceof User && $notifiable->id === $this->booking->company_id;
        $vehicle = $this->booking->vehicle->name;
        $pickup = $this->booking->pickup_at->format('M j, g:i A');

        [$title, $lines] = match ($this->status) {
            BookingStatus::Approved => [
                __('Your request was approved'),
                [
                    __('The rental company approved your request for the :vehicle on :pickup.', ['vehicle' => $vehicle, 'pickup' => $pickup]),
                    __('Accept the rental terms, verify your two IDs, and sign the contract to continue to payment.'),
                ],
            ],
            BookingStatus::Declined => [
                __('Your request was declined'),
                [
                    __('Your request for the :vehicle was declined.', ['vehicle' => $vehicle]),
                    __('Reason: :reason', ['reason' => $this->booking->decline_reason ?? __('None given')]),
                ],
            ],
            BookingStatus::Confirmed => $isCompany
                ? [
                    __('Booking confirmed — payment held by CarHub'),
                    [
                        __(':renter paid ₱:total to CarHub for your :vehicle. Hand it over on :pickup.', ['renter' => $this->booking->renter->name, 'total' => number_format($this->booking->total), 'vehicle' => $vehicle, 'pickup' => $pickup]),
                        __('CarHub holds your ₱:amount until the renter confirms in CarHub that they have the vehicle, then releases it to you.', ['amount' => number_format($this->booking->subtotal)]),
                    ],
                ]
                : [
                    __('Payment received — booking confirmed'),
                    [
                        __('Your ₱:total payment went through. Your :vehicle is confirmed for :pickup.', ['total' => number_format($this->booking->total), 'vehicle' => $vehicle, 'pickup' => $pickup]),
                        __('The exact pickup point and the rental company\'s contact number are now on your trip page.'),
                    ],
                ],
            BookingStatus::Ongoing => $isCompany
                ? [
                    __('Rental started'),
                    [__('You handed over the :vehicle. It is due back :return.', ['vehicle' => $vehicle, 'return' => $this->booking->return_at->format('M j, g:i A')])],
                ]
                : [
                    __('Your trip has started'),
                    [
                        __('Once you have the :vehicle, confirm it on your trip page. Please return it by :return.', ['vehicle' => $vehicle, 'return' => $this->booking->return_at->format('M j, g:i A')]),
                        __('CarHub holds your payment until you confirm, so the rental company is only paid once you really have the car.'),
                    ],
                ],
            BookingStatus::Completed => $isCompany
                ? [
                    __('Rental completed'),
                    [__('The :vehicle is back and the rental is closed.', ['vehicle' => $vehicle])],
                ]
                : [
                    __('Trip complete — how was it?'),
                    [__('Thanks for renting the :vehicle. Leave a rating to help other renters.', ['vehicle' => $vehicle])],
                ],
            BookingStatus::Cancelled => [
                __('Booking cancelled'),
                [__('The booking for the :vehicle on :pickup was cancelled.', ['vehicle' => $vehicle, 'pickup' => $pickup])],
            ],
            BookingStatus::Expired => [
                __('Booking expired'),
                [__('The booking for the :vehicle on :pickup expired before it was completed.', ['vehicle' => $vehicle, 'pickup' => $pickup])],
            ],
            default => [
                __('Booking update'),
                [__('The booking for the :vehicle is now: :status.', ['vehicle' => $vehicle, 'status' => $this->status->label()])],
            ],
        };

        return [
            'title' => $title,
            'lines' => $lines,
            'url' => $isCompany ? route('company.bookings.show', $this->booking) : route('trips.show', $this->booking),
        ];
    }
}
