<?php

namespace App\Notifications;

use App\Actions\Identite\ChangerAdresse;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Envoyé à la nouvelle adresse. Le lien ne sert qu'à la personne connectée au compte. */
class ConfirmerNouvelleAdresse extends Notification
{
    public function __construct(private string $lien) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirmer votre nouvelle adresse sur NTanova')
            ->greeting('Bonjour,')
            ->line('Une personne a demandé à utiliser cette adresse pour son compte NTanova.')
            ->line('Si c’est vous, ouvrez ce lien. Si vous n’êtes plus connecté, entrez d’abord avec votre adresse actuelle.')
            ->action('Confirmer ma nouvelle adresse', $this->lien)
            ->line('Ce lien vaut '.ChangerAdresse::MINUTES.' minutes. D’ici là, rien ne change.')
            ->line('Si ce n’est pas vous, ignorez ce message.');
    }
}
