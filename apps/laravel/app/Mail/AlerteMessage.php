<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aucun modèle ni texte saisi dans le courriel. La lecture exige la connexion à l'administration. */
final class AlerteMessage extends Mailable
{
    public function __construct(public readonly string $reference) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'NTanova · Nouvelle demande à consulter');
    }

    public function content(): Content
    {
        return new Content(view: 'courriels.alerte-message');
    }
}
