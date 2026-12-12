<?php

namespace App\Notifications;

use App\Models\SafetyAlert;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A renter asked for help during a trip. Sent to the rental company and every
 * administrator straight away, not queued, so it is never stuck behind other mail.
 */
class SafetyAlertRaised extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public SafetyAlert $alert)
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
        $booking = $this->alert->booking;
        $renter = $this->alert->user;

        $mail = (new MailMessage)
            ->error()
            ->subject($this->title())
            ->line($this->body())
            ->line(__('Call the renter: :phone', ['phone' => $renter->phone ?? __('no phone on file')]));

        if (filled($renter->emergency_contact_phone)) {
            $mail->line(__('Their emergency contact: :name (:relationship), :phone', [
                'name' => $renter->emergency_contact_name,
                'relationship' => $renter->emergency_contact_relationship ?? __('contact'),
                'phone' => $renter->emergency_contact_phone,
            ]));
        }

        if ($mapUrl = $this->alert->mapUrl()) {
            $mail->line(__('Where they are: :url', ['url' => $mapUrl]));
        }

        return $mail->action(__('Open the booking'), $this->url($notifiable, $booking->reference));
    }

    /**
     * Get the array representation of the notification, shown in the app.
     *
     * @return array{title: string, body: string, url: string, booking: string, alert: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => $this->url($notifiable, $this->alert->booking->reference),
            'booking' => $this->alert->booking->reference,
            'alert' => $this->alert->id,
        ];
    }

    /**
     * What happened.
     */
    protected function title(): string
    {
        return __('Help needed: :renter (:kind)', ['renter' => $this->alert->user->name, 'kind' => $this->alert->kind->label()]);
    }

    /**
     * What the renter said and where they are.
     */
    protected function body(): string
    {
        $booking = $this->alert->booking;
        $where = match ($this->alert->location_source) {
            SafetyAlert::SOURCE_PHONE => __('Location from their phone is attached.'),
            SafetyAlert::SOURCE_TRACKER => __('Location from the car\'s GPS tracker is attached.'),
            default => __('No location was available.'),
        };

        return trim(__(':renter pressed the help button on booking :reference (:vehicle).', [
            'renter' => $this->alert->user->name,
            'reference' => $booking->reference,
            'vehicle' => $booking->vehicle->name,
        ]).' '.($this->alert->message ? '“'.$this->alert->message.'” ' : '').$where);
    }

    /**
     * The booking page the reader can open.
     */
    protected function url(object $notifiable, string $reference): string
    {
        return $notifiable instanceof User && $notifiable->isAdmin()
            ? route('admin.bookings.show', $reference)
            : route('company.bookings.show', $reference);
    }
}
