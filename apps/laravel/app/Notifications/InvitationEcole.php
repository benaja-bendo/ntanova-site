<?php

namespace App\Notifications;

use App\Models\SchoolInvitation;
use App\Support\AccesEnPhrases;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

/**
 * Le courrier d'une invitation d'école. Il ne porte ni jeton ni lien d'acceptation : il nomme l'établissement,
 * le lieu, ce qui est confié et la date limite, puis renvoie vers « Mon compte », où la personne connectée voit ses invitations.
 */
class InvitationEcole extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public SchoolInvitation $invitation)
    {
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 1800];
    }

    /**
     * Envoie le courrier à l'adresse invitée, sans compte à créer ni à trouver.
     */
    public static function envoyer(SchoolInvitation $invitation): void
    {
        Notifications::route('mail', $invitation->email)->notify(new self($invitation));
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Une invitation annulée, acceptée ou échue avant l'envoi ne part plus.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return SchoolInvitation::query()->encoreOffertes()->whereKey($this->invitation->getKey())->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invitation = $this->invitation->loadMissing(['institution', 'campus', 'fonction']);
        $limite = $invitation->expires_at->copy()->timezone('Africa/Brazzaville')->locale('fr')->isoFormat('Do MMMM YYYY');

        $message = (new MailMessage)
            ->subject('Invitation à rejoindre une école sur NTanova')
            ->greeting('Bonjour,')
            ->line('NTanova vous invite à rejoindre l’école « '.$invitation->institution->name.' ».')
            ->line('Ce que l’école vous confie : '.AccesEnPhrases::confie($invitation));

        if ($invitation->campus !== null) {
            $message->line('Lieu : '.$invitation->campus->displayName().'.');
        }

        return $message
            ->line('L’invitation est valable jusqu’au '.$limite.'.')
            ->line('Connectez-vous ou créez un compte avec cette adresse, confirmez-la, puis ouvrez « Mon compte » : l’invitation s’y trouve.')
            ->action('Ouvrir mon compte', route('mon-compte'))
            ->line('Si vous ne connaissez pas cette école, ignorez ce message : sans votre accord, rien ne change.');
    }
}
