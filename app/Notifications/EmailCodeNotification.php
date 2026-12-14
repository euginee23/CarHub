<?php

namespace App\Notifications;

use App\Enums\EmailCodePurpose;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A six-digit code to verify the email address or finish logging in, in the same
 * style as BeCISS's code email. Sent right away, not queued, like BeCISS: the
 * person is waiting on the page for it.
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
            ->view(['html' => 'emails.email-code', 'text' => 'emails.email-code-text'], [
                'code' => $this->code,
                'name' => $notifiable->name ?? __('there'),
                'title' => $this->purpose === EmailCodePurpose::Verify ? __('Verify your email') : __('Your login code'),
                'intro' => $this->purpose === EmailCodePurpose::Verify
                    ? __('Welcome to CarHub. To finish setting up your account, enter the 6-digit code below.')
                    : __('Someone, hopefully you, is logging in to your CarHub account on a new phone or computer. Enter the 6-digit code below to finish.'),
                'minutes' => $this->minutes,
            ]);
    }
}
