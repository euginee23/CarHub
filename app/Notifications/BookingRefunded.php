<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An administrator settled a dispute by refunding the renter: the renter gets
 * their money back and the rental company is not paid for the booking.
 */
class BookingRefunded extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Booking $booking)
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

        return (new MailMessage)
            ->subject($content['title'])
            ->line($content['body'])
            ->line(__('Reason: :reason', ['reason' => $this->booking->refund_reason]))
            ->action(__('View booking'), $content['url']);
    }

    /**
     * Get the array representation of the notification, shown in the app.
     *
     * @return array{title: string, body: string, url: string, booking: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->content($notifiable),
            'booking' => $this->booking->reference,
        ];
    }

    /**
     * What to tell this recipient.
     *
     * @return array{title: string, body: string, url: string}
     */
    protected function content(object $notifiable): array
    {
        $vehicle = $this->booking->vehicle->name;

        if ($notifiable instanceof User && $notifiable->id === $this->booking->company_id) {
            return [
                'title' => __('Renter refunded — no payout for this booking'),
                'body' => __('CarHub refunded the renter for the :vehicle booking :reference, so it will not be paid out. Reason: :reason', [
                    'vehicle' => $vehicle,
                    'reference' => $this->booking->reference,
                    'reason' => $this->booking->refund_reason,
                ]),
                'url' => route('company.bookings.show', $this->booking),
            ];
        }

        $account = $this->booking->refundAccount();

        return [
            'title' => __('Your payment is being refunded'),
            'body' => $account
                ? __('CarHub is refunding your ₱:total for the :vehicle to :account. You will get the transfer reference once it is sent. Reason: :reason', [
                    'total' => number_format($this->booking->total),
                    'vehicle' => $vehicle,
                    'account' => $account->describe(masked: true),
                    'reason' => $this->booking->refund_reason,
                ])
                : __('CarHub is refunding your ₱:total for the :vehicle. Open your trip and tell CarHub where to send it: GCash, Maya or a bank account. Reason: :reason', [
                    'total' => number_format($this->booking->total),
                    'vehicle' => $vehicle,
                    'reason' => $this->booking->refund_reason,
                ]),
            'url' => route('trips.show', $this->booking),
        ];
    }
}
