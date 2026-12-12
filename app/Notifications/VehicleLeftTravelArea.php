<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The GPS tracker placed a rented vehicle beyond the travel area the renter
 * agreed to. Sent to both the renter and the rental company, once per trip.
 */
class VehicleLeftTravelArea extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Booking $booking, public float $distanceKm)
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
            ->line($this->body($notifiable))
            ->action(__('See the trip'), $this->url($notifiable));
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
            'body' => $this->body($notifiable),
            'url' => $this->url($notifiable),
            'booking' => $this->booking->reference,
        ];
    }

    /**
     * What happened.
     */
    protected function title(): string
    {
        return __('The :vehicle left the agreed travel area', ['vehicle' => $this->booking->vehicle->name]);
    }

    /**
     * What it means for the reader.
     */
    protected function body(object $notifiable): string
    {
        $replacements = [
            'km' => number_format($this->distanceKm, 1),
            'reference' => $this->booking->reference,
            'rate' => number_format($this->booking->vehicle->out_of_area_rate_per_km),
        ];

        return $this->isRenter($notifiable)
            ? __('The GPS tracker places the car about :km km from the pickup point, beyond what you booked (:reference). Each extra km costs ₱:rate there and back, paid to the rental company when you return the car.', $replacements)
            : __('The GPS tracker places the car about :km km from the pickup point, beyond what the renter booked (:reference). CarHub works out the extra distance fee when you record the return.', $replacements);
    }

    /**
     * The trip page the reader can open.
     */
    protected function url(object $notifiable): string
    {
        return $this->isRenter($notifiable)
            ? route('trips.show', $this->booking)
            : route('company.bookings.show', $this->booking);
    }

    /**
     * Whether the notification is going to the booking's renter.
     */
    protected function isRenter(object $notifiable): bool
    {
        return $notifiable instanceof User && $notifiable->id === $this->booking->renter_id;
    }
}
