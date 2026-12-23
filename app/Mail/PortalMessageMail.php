<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Reine Textmail des Portals (#192): keine Bilder, keine Zählpixel, keine Namen der verwaltenden Personen. */
final class PortalMessageMail extends Mailable
{
    /** @param  list<string>  $lines  Absätze */
    public function __construct(private readonly string $about, private readonly string $organization, private readonly array $lines) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: (string) preg_replace('/\s+/u', ' ', "{$this->about}: {$this->organization}"));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.portal', with: ['lines' => $this->lines]);
    }
}
