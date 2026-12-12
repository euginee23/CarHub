<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The renter says they left the vehicle back with the rental company, which now
 * inspects it and records the return.
 */
class VehicleReturnedByRenter extends Notification implements ShouldQueue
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
            ->action(__('Record the return'), route('company.bookings.show', $this->booking));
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
            'url' => route('company.bookings.show', $this->booking),
            'booking' => $this->booking->reference,
        ];
    }

    /**
     * What happened.
     */
    protected function title(): string
    {
        return __(':renter returned the :vehicle', ['renter' => $this->booking->renter->name, 'vehicle' => $this->booking->vehicle->name]);
    }

    /**
     * What the rental company does next.
     */
    protected function body(): string
    {
        return __('The renter says they left the :vehicle back with you (booking :reference). Inspect it, take photos of its condition, and record the return.', [
            'vehicle' => $this->booking->vehicle->name,
            'reference' => $this->booking->reference,
        ]);
    }
}
