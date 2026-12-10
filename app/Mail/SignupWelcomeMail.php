<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SignupWelcomeMail extends Mailable
{
    public function __construct(public string $recipientName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Welcome to Aayojan AI Ping!');
    }

    public function content(): Content
    {
        $url = rtrim((string) config('app.url'), '/');

        return new Content(
            view: 'emails.signup-welcome',
            with: [
                'appUrl' => $url,
                'logoUrl' => $url.'/'.ltrim((string) config('branding.logo'), '/'),
                'supportEmail' => 'info@aayojanai.com',
            ],
        );
    }
}
