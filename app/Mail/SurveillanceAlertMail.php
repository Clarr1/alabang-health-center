<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

class SurveillanceAlertMail extends Mailable
{
    /** @param array<string, mixed> $notification */
    public function __construct(public array $notification) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: new Address($this->notification['from_address'], $this->notification['from_name']), subject: $this->notification['subject']);
    }

    public function headers(): Headers
    {
        return new Headers(text: ['Resend-Idempotency-Key' => 'sew/'.$this->notification['id']]);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.surveillance-alert', with: ['alert' => $this->notification['snapshot']]);
    }
}
