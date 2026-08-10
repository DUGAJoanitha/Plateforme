<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// Intentionally not ShouldQueue: QUEUE_CONNECTION=database in this app, and
// with no queue worker guaranteed to be running in dev, a queued invite would
// silently sit in the `jobs` table forever — the new member needs their
// credentials delivered immediately, same reasoning as TwoFactorCodeNotification.
class UserInvitedNotification extends Notification
{
    public function __construct(public readonly string $temporaryPassword)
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
            ->subject('Votre compte NEXOVA a été créé')
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line('Un compte vous a été créé sur la plateforme NEXOVA.')
            ->line('Voici vos identifiants de connexion :')
            ->line('E-mail : '.$notifiable->email)
            ->line('Mot de passe temporaire : '.$this->temporaryPassword)
            ->line('Pour des raisons de sécurité, vous devrez choisir un nouveau mot de passe dès votre première connexion.')
            ->action('Se connecter', config('app.frontend_url').'/login')
            ->line("Si vous ne vous attendiez pas à cet e-mail, contactez votre administrateur.");
    }
}
