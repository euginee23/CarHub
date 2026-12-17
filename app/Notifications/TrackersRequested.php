<?php

namespace App\Notifications;

use App\Models\TrackerRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A rental company asked for GPS trackers, so an administrator must approve or decline it.
 */
class TrackersRequested extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public TrackerRequest $trackerRequest)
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
            ->action(__('Answer the request'), $content['url']);
    }

    /**
     * Get the array representation of the notification, shown in the app.
     *
     * @return array{title: string, body: string, url: string, tracker_request: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->content(),
            'tracker_request' => $this->trackerRequest->id,
        ];
    }

    /**
     * What to tell the administrators.
     *
     * @return array{title: string, body: string, url: string}
     */
    protected function content(): array
    {
        $vehicles = $this->trackerRequest->vehicles()->map(fn ($vehicle) => $vehicle->name)->implode(', ');

        $body = trans_choice(':company asks for :count GPS tracker.|:company asks for :count GPS trackers.', $this->trackerRequest->quantity, [
            'company' => $this->trackerRequest->company_name ?: $this->trackerRequest->company->displayName(),
            'count' => $this->trackerRequest->quantity,
        ]);

        if ($this->trackerRequest->company_address) {
            $body .= ' '.__('Address: :address.', ['address' => rtrim($this->trackerRequest->company_address, '.')]);
        }

        if ($vehicles !== '') {
            $body .= ' '.__('For: :vehicles.', ['vehicles' => $vehicles]);
        }

        if ($this->trackerRequest->note) {
            $body .= ' '.__('Note: :note', ['note' => $this->trackerRequest->note]);
        }

        return [
            'title' => __('GPS tracker request'),
            'body' => $body,
            'url' => route('admin.trackers.index'),
        ];
    }
}
