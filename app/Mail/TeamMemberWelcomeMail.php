<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TeamMemberWelcomeMail extends Mailable
{
    public function __construct(public string $memberName, public string $setupUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Aayojan AI Ping account is ready');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.team-member-welcome');
    }
}
