<?php

namespace App\Notifications;

use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An administrator could not find the money a renter said they paid by QR. The
 * renter can pay or send their receipt again before the payment deadline.
 */
class ManualPaymentRejected extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Payment $payment)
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
        $content = $this->content();

        return (new MailMessage)
            ->subject($content['title'])
            ->line($content['body'])
            ->action(__('Try again'), $content['url']);
    }

    /**
     * Get the array representation of the notification, shown in the app.
     *
     * @return array{title: string, body: string, url: string, booking: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->content(),
            'booking' => $this->payment->booking->reference,
        ];
    }

    /**
     * What to tell the renter.
     *
     * @return array{title: string, body: string, url: string}
     */
    protected function content(): array
    {
        $booking = $this->payment->booking;

        return [
            'title' => __('We could not confirm your payment'),
            'body' => __('CarHub could not find your ₱:amount payment for the :vehicle (booking :reference): “:reason” Pay again or send the right receipt before :deadline, or the booking will expire.', [
                'amount' => number_format($this->payment->amountInPesos(), 2),
                'vehicle' => $booking->vehicle->name,
                'reference' => $booking->reference,
                'reason' => $this->payment->failure_reason,
                'deadline' => $booking->payment_due_at?->format('M j, g:i A') ?? __('the deadline'),
            ]),
            'url' => route('trips.checkout', $booking),
        ];
    }
}
