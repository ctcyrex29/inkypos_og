<?php

namespace App\Outbox;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The one email layout: InkyPOS heading, paragraphs, an optional button and footer. Text is escaped by Blade. */
final class OutboxMail extends Mailable
{
    /** @param array{heading?: string, lines: list<string>, action?: array{label: string, url: string}, footer?: string} $content */
    public function __construct(private readonly string $mailSubject, private readonly array $content) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.message',
            text: 'mail.message-text',
            with: [
                'heading' => $this->content['heading'] ?? $this->mailSubject,
                'lines' => $this->content['lines'] ?? [],
                'action' => $this->content['action'] ?? null,
                'footer' => $this->content['footer'] ?? 'InkyPOS by Inkgenius Technologies',
            ],
        );
    }
}
