<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OpsAlertMail extends Mailable
{
    public function __construct(
        public string $jobName,
        public string $queue,
        public string $failedAt,
        public int $skipped,
        public string $statusUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Background job failed: '.$this->jobName,
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.ops-alert-text',
        );
    }
}
