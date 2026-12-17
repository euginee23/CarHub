<?php

namespace App\Notifications;

use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A renter says they paid by scanning the administrator's QR. CarHub cannot see
 * that money, so an administrator must check the account and confirm or reject it.
 */
class ManualPaymentSubmitted extends Notification implements ShouldQueue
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
            ->action(__('Check the payment'), $content['url']);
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
     * What to tell the administrators.
     *
     * @return array{title: string, body: string, url: string}
     */
    protected function content(): array
    {
        $booking = $this->payment->booking;

        return [
            'title' => __('Payment to check'),
            'body' => __(':renter says they paid ₱:amount by QR for the :vehicle (booking :reference), receipt :receipt. Check your account, then confirm or reject it.', [
                'renter' => $booking->renter->name,
                'amount' => number_format($this->payment->amountInPesos(), 2),
                'vehicle' => $booking->vehicle->name,
                'reference' => $booking->reference,
                'receipt' => $this->payment->payer_reference,
            ]),
            'url' => route('admin.payments.index'),
        ];
    }
}
