<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

// Intentionally not ShouldQueue: the login/2FA flow needs the code delivered
// immediately, without depending on a queue worker running.
class TwoFactorCodeNotification extends Notification
{
    public function __construct(public readonly string $code)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Votre code de vérification NEXOVA')
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line('Voici votre code de vérification à usage unique :')
            ->line(new HtmlString('<h1 style="letter-spacing:6px;font-size:32px;">'.$this->code.'</h1>'))
            ->line('Ce code expire dans 10 minutes.')
            ->line("Si vous n'êtes pas à l'origine de cette demande, vous pouvez ignorer cet email.");
    }
}
