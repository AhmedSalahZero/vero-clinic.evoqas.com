<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "You have been added to <clinic> — choose your password."
 *
 * Sent straight away (not queued) so the owner finds out immediately if
 * the mail cannot be delivered, rather than discovering it a day later.
 * The link is a normal password-reset link, so it expires with them; the
 * Users screen has a "Resend invitation" button for that case.
 */
class InvitationNotification extends Notification
{
    public function __construct(
        private readonly string $token,
        private readonly string $clinicName,
        private readonly string $roleLabel,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = in_array($notifiable->language, ['en', 'ar'], true) ? $notifiable->language : app()->getLocale();

        $url = url(route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false));

        return (new MailMessage)
            ->subject(__('emails.invitation.subject', ['clinic' => $this->clinicName], $locale))
            ->view(['emails.invitation', 'emails.text.invitation'], [
                'user'          => $notifiable,
                'url'           => $url,
                'clinic'        => $this->clinicName,
                'role'          => $this->roleLabel,
                'expireMinutes' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
                'locale'        => $locale,
            ]);
    }
}
