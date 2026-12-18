<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class CodeDeRecuperation extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(#[\SensitiveParameter] public readonly string $code)
    {
        $this->onConnection('sync');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Votre code de récupération NTanova');
    }

    public function content(): Content
    {
        return new Content(text: 'courriels.recuperation');
    }
}
