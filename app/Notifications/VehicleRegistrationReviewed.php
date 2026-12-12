<?php

namespace App\Notifications;

use App\Enums\DocumentStatus;
use App\Models\Vehicle;
use App\Models\VerificationDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An administrator checked a vehicle's OR/CR: verified, or not accepted with a reason.
 */
class VehicleRegistrationReviewed extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Vehicle $vehicle, public VerificationDocument $document)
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
            ->action(__('Open the listing'), $content['url']);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array{title: string, body: string, url: string, status: string}
     */
    public function toArray(object $notifiable): array
    {
        return [...$this->content(), 'status' => $this->document->status->value];
    }

    /**
     * What to tell the rental company.
     *
     * @return array{title: string, body: string, url: string}
     */
    protected function content(): array
    {
        $vehicle = $this->vehicle->name.' ('.$this->vehicle->plate_number.')';

        return [
            'title' => $this->document->status === DocumentStatus::Approved
                ? __('Registration verified')
                : __('OR/CR not accepted'),
            'body' => $this->document->status === DocumentStatus::Approved
                ? __('CarHub checked the OR/CR of your :vehicle. Renters now see it as registration verified.', ['vehicle' => $vehicle])
                : __('CarHub could not accept the OR/CR of your :vehicle: :reason Upload a clear, current OR/CR on the listing.', ['vehicle' => $vehicle, 'reason' => $this->document->rejection_reason]),
            'url' => route('company.vehicles.edit', $this->vehicle),
        ];
    }
}
