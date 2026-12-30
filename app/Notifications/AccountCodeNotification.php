<?php

namespace App\Notifications;

use App\Services\AccountCodeService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountCodeNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly string $purpose,
        private readonly string $mailer,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $isVerification = $this->purpose === AccountCodeService::EMAIL_VERIFICATION;
        $action = $isVerification ? 'verify your email address' : 'reset your password';

        return (new MailMessage)
            ->mailer($this->mailer)
            ->subject($isVerification ? 'Verify your AirLipa email' : 'Reset your AirLipa password')
            ->greeting('AirLipa account security')
            ->line("Use this code to {$action}:")
            ->line($this->code)
            ->line('This code expires in 10 minutes and can be used once.')
            ->line('Never share this code with anyone.');
    }
}
