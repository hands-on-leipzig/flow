<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TeamNameChangedMail extends Mailable
{
    public function __construct(
        public readonly string $eventName,
        public readonly string $previousName,
        public readonly string $teamName,
        public readonly string $flowUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Teamname geändert: '.trim($this->teamName));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.team-name-changed');
    }
}
