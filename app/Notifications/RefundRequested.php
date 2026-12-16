<?php

namespace App\Notifications;

use App\Enums\RefundRequestType;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The renter asked for a refund (no vehicle, or the wrong or a broken one).
 * Administrators decide; the rental company is told its payout is on hold.
 */
class RefundRequested extends Notification implements ShouldQueue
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
        $details = [
            'renter' => $this->booking->renter->name,
            'vehicle' => $this->booking->vehicle->name,
            'reference' => $this->booking->reference,
            'reason' => $this->booking->refund_request_reason,
            'type' => ($this->booking->refund_request_type ?? RefundRequestType::Other)->label(),
        ];

        if ($notifiable instanceof User && $notifiable->isAdmin()) {
            return [
                'title' => __('Refund requested'),
                'body' => __(':renter asked for a refund on the :vehicle (booking :reference). :type: “:reason”', $details),
                'url' => route('admin.refunds'),
            ];
        }

        return [
            'title' => __('The renter asked for a refund'),
            'body' => __(':renter asked CarHub for a refund on the :vehicle. :type: “:reason” CarHub holds your payout while it looks into this. If you already handed the car over, tell CarHub your side on the booking page.', $details),
            'url' => route('company.bookings.show', $this->booking),
        ];
    }
}
