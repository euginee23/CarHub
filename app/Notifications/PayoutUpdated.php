<?php

namespace App\Notifications;

use App\Enums\PayoutStatus;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The rental company's payout moved on: the renter confirmed they have the
 * vehicle (so an administrator can release it), or it was released.
 */
class PayoutUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Booking $booking, public PayoutStatus $status)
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
     * @return array{title: string, body: string, url: string, booking: string, payout: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->content($notifiable),
            'booking' => $this->booking->reference,
            'payout' => $this->status->value,
        ];
    }

    /**
     * What to tell this recipient.
     *
     * @return array{title: string, body: string, url: string}
     */
    protected function content(object $notifiable): array
    {
        $amount = number_format($this->booking->subtotal);
        $vehicle = $this->booking->vehicle->name;

        if ($notifiable instanceof User && $notifiable->isAdmin()) {
            return [
                'title' => __('Payout ready to release'),
                'body' => __(':renter confirmed they have the :vehicle (booking :reference). Release ₱:amount to :company.', [
                    'renter' => $this->booking->renter->name,
                    'vehicle' => $vehicle,
                    'reference' => $this->booking->reference,
                    'amount' => $amount,
                    'company' => $this->booking->company->displayName(),
                ]),
                'url' => route('admin.payouts', ['status' => PayoutStatus::Ready->value]),
            ];
        }

        $url = route('company.bookings.show', $this->booking);

        return $this->status === PayoutStatus::Released
            ? [
                'title' => __('Payout released'),
                'body' => __('CarHub sent ₱:amount for the :vehicle rental to :account.', [
                    'amount' => $amount,
                    'vehicle' => $vehicle,
                    'account' => $this->booking->payout_destination ?? __('your payout account'),
                ]).($this->booking->payout_reference ? ' '.__('Transfer reference: :transfer.', ['transfer' => $this->booking->payout_reference]) : ''),
                'url' => $url,
            ]
            : [
                'title' => __('Renter confirmed they have the vehicle'),
                'body' => ($this->booking->picked_up_at === null
                    ? __(':renter confirmed they have the :vehicle. CarHub will now release your ₱:amount. Please also record the handover in CarHub.', ['renter' => $this->booking->renter->name, 'vehicle' => $vehicle, 'amount' => $amount])
                    : __(':renter confirmed they have the :vehicle. CarHub will now release your ₱:amount.', ['renter' => $this->booking->renter->name, 'vehicle' => $vehicle, 'amount' => $amount]))
                    .($this->booking->company->payoutAccount() === null ? ' '.__('Add your payout account on the Payouts page so CarHub knows where to send it.') : ''),
                'url' => $url,
            ];
    }
}
