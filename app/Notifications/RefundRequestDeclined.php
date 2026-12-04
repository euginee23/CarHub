<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An administrator looked into the renter's refund request and did not
 * grant it, so the payment carries on toward the rental company.
 */
class RefundRequestDeclined extends Notification implements ShouldQueue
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
        $details = ['vehicle' => $this->booking->vehicle->name, 'note' => $this->booking->refund_request_decline_note];

        if ($notifiable instanceof User && $notifiable->id === $this->booking->company_id) {
            return [
                'title' => __('Refund request declined'),
                'body' => __('CarHub looked into the renter’s refund request for the :vehicle and declined it, so your payout carries on. Note: :note', $details),
                'url' => route('company.bookings.show', $this->booking),
            ];
        }

        return [
            'title' => __('Your refund request was declined'),
            'body' => __('CarHub looked into your refund request for the :vehicle and could not approve it. Note: :note', $details),
            'url' => route('trips.show', $this->booking),
        ];
    }
}
