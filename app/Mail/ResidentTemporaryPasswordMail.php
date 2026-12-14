<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Temporary password for a self-registered chatbot resident. Passed only into the view; not queued.
 */
class ResidentTemporaryPasswordMail extends Mailable
{
    public function __construct(
        private readonly string $residentName,
        private readonly string $temporaryPassword,
        private readonly string $loginUrl,
        private readonly int $expiryHours = 24,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your LMLinga temporary password');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.resident-temporary-password',
            with: [
                'residentName' => $this->residentName,
                'temporaryPassword' => $this->temporaryPassword,
                'loginUrl' => $this->loginUrl,
                'expiryHours' => $this->expiryHours,
            ],
        );
    }
}
