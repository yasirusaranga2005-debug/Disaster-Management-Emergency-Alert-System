<?php

namespace App\Services;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ProfileEmailCode extends Notification
{
    public function __construct(public readonly string $code, public readonly bool $newAddress) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->newAddress ? 'DMEAS · Verify your new email' : 'DMEAS · Confirm your email change')
            ->greeting('DMEAS account security')
            ->line($this->newAddress ? 'Enter this code in the new email field on your Security page.'
                : 'Enter this code in the current email field on your Security page.')
            ->line($this->code)
            ->line('Use it within 15 minutes. Keep both codes private.')
            ->line('If you did not request this change, do not share the code. Review your account security.');
    }
}
