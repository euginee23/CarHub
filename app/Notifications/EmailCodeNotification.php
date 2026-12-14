<?php

namespace App\Notifications;

use App\Enums\EmailCodePurpose;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A six-digit code to verify the email address or finish logging in. Sent right
 * away, not queued: the person is waiting on the page for it.
 */
class EmailCodeNotification extends Notification
{
    /**
     * Create a new notification instance.
     */
    public function __construct(public string $code, public EmailCodePurpose $purpose, public int $minutes)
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
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Your CarHub code: :code', ['code' => $this->code]))
            ->line(__('Use this code to :purpose on CarHub:', ['purpose' => $this->purpose->label()]))
            ->line('**'.$this->code.'**')
            ->line(__('It works for :minutes minutes. Never share it: CarHub staff and rental companies will never ask you for it.', ['minutes' => $this->minutes]))
            ->line(__('If this was not you, someone may know your password. Change it in your account settings.'));
    }
}
