<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An administrator approved the renter's two IDs and selfie together, so they can book.
 */
class IdentityVerified extends Notification implements ShouldQueue
{
    use Queueable;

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
            ->subject(__('Your identity is verified'))
            ->line(__('An administrator approved your two IDs and your selfie. You can now book vehicles on CarHub.'))
            ->action(__('Find a car to rent'), route('vehicles.index'));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array{title: string, body: string, url: string, status: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => __('Identity verified'),
            'body' => __('Your two IDs and your selfie were approved. You can now book vehicles.'),
            'url' => route('vehicles.index'),
            'status' => 'approved',
        ];
    }
}
