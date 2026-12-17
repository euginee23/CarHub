<?php

namespace App\Notifications;

use App\Enums\TrackerRequestStatus;
use App\Models\TrackerRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An administrator approved or declined the rental company's GPS tracker request.
 */
class TrackerRequestAnswered extends Notification implements ShouldQueue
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
            ->action(__('See your trackers'), $content['url']);
    }

    /**
     * Get the array representation of the notification, shown in the app.
     *
     * @return array{title: string, body: string, url: string, tracker_request: int, status: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->content(),
            'tracker_request' => $this->trackerRequest->id,
            'status' => $this->trackerRequest->status->value,
        ];
    }

    /**
     * What to tell the rental company.
     *
     * @return array{title: string, body: string, url: string}
     */
    protected function content(): array
    {
        $approved = $this->trackerRequest->status === TrackerRequestStatus::Approved;

        $body = $approved
            ? trans_choice('CarHub approved your request for :count GPS tracker. It appears under Your trackers once it is given to you.|CarHub approved your request for :count GPS trackers. They appear under Your trackers once they are given to you.', $this->trackerRequest->quantity, ['count' => $this->trackerRequest->quantity])
            : trans_choice('CarHub declined your request for :count GPS tracker.|CarHub declined your request for :count GPS trackers.', $this->trackerRequest->quantity, ['count' => $this->trackerRequest->quantity]);

        if ($this->trackerRequest->answer_note) {
            $body .= ' '.__('Note: :note', ['note' => $this->trackerRequest->answer_note]);
        }

        return [
            'title' => $approved ? __('GPS tracker request approved') : __('GPS tracker request declined'),
            'body' => $body,
            'url' => route('company.trackers.index'),
        ];
    }
}
