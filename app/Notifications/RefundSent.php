<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * CarHub sent the renter's refund: to which account, and with what reference,
 * so they can find it in their GCash, Maya or bank history.
 */
class RefundSent extends Notification implements ShouldQueue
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
        return (new MailMessage)
            ->subject($this->title())
            ->line($this->body())
            ->action(__('View booking'), route('trips.show', $this->booking));
    }

    /**
     * Get the array representation of the notification, shown in the app.
     *
     * @return array{title: string, body: string, url: string, booking: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => route('trips.show', $this->booking),
            'booking' => $this->booking->reference,
        ];
    }

    /**
     * What happened.
     */
    protected function title(): string
    {
        return __('Your ₱:total refund was sent', ['total' => number_format($this->booking->total)]);
    }

    /**
     * Where the money went and how to find it.
     */
    protected function body(): string
    {
        return __('CarHub sent ₱:total for booking :reference to :account on :date. Transfer reference: :transfer.', [
            'total' => number_format($this->booking->total),
            'reference' => $this->booking->reference,
            'account' => $this->booking->refundAccount()?->describe(masked: true) ?? __('your account'),
            'date' => $this->booking->refund_sent_at?->format('M j, Y g:i A'),
            'transfer' => $this->booking->refund_reference,
        ]);
    }
}
