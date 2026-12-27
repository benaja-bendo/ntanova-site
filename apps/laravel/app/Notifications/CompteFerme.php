<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** Prévient la personne : si ce n'est pas elle, elle peut encore tout rouvrir. */
class CompteFerme extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public Carbon $effacement)
    {
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 1800];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $jour = $this->effacement->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY');

        return (new MailMessage)->subject('Votre compte NTanova est fermé')->greeting('Bonjour,')
            ->line('Votre compte est fermé : il n’ouvre plus aucune école ni aucun message.')
            ->line('Votre nom et votre adresse seront effacés à partir du '.$jour.'. Avant ce jour, connectez-vous pour rouvrir votre compte.')
            ->line('Si ce n’est pas vous, rouvrez-le maintenant et changez votre mot de passe.')
            ->action('Rouvrir mon compte', route('login'));
    }
}
