<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An administrator asks the renter to confirm they have the vehicle, so the
 * payment CarHub is holding can be released to the rental company.
 */
class VehicleReceiptReminder extends Notification implements ShouldQueue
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
            ->line(__('If you did not get the car, do not confirm. Reply to this email or contact CarHub instead.'))
            ->action(__('Confirm on your trip page'), route('trips.show', $this->booking));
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
     * The question the renter is asked.
     */
    protected function title(): string
    {
        return __('Do you have the :vehicle?', ['vehicle' => $this->booking->vehicle->name]);
    }

    /**
     * What CarHub needs from the renter.
     */
    protected function body(): string
    {
        return __('Once you have the :vehicle and its keys, confirm it on your trip page. CarHub holds your payment until you do.', ['vehicle' => $this->booking->vehicle->name]);
    }
}
