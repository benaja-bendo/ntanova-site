<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Prévient l'ancienne adresse, sans lui dire la nouvelle. */
class AdresseDuCompte extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public bool $changee)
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
        $message = (new MailMessage)
            ->subject($this->changee ? 'L’adresse de votre compte NTanova a changé' : 'Changement d’adresse demandé sur NTanova')
            ->greeting('Bonjour,');

        return ($this->changee
            ? $message->line('Votre compte NTanova utilise maintenant une autre adresse. Celle-ci ne permet plus d’y entrer.')
                ->line('Si ce n’est pas vous, écrivez-nous tout de suite.')
            : $message->line('Une autre adresse a été demandée pour votre compte NTanova. Rien ne change tant qu’elle n’est pas confirmée.')
                ->line('Si ce n’est pas vous, changez votre mot de passe dans « Mon compte », puis écrivez-nous.')
        )->action('Écrire à NTanova', route('contact'));
    }
}
