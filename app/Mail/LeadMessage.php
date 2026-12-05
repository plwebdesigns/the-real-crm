<?php

namespace App\Mail;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;

class LeadMessage extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Lead $lead,
        public User $sender,
        public string $emailSubject,
        public string $emailBody,
        public string $messageId,
        public string $replyToAddress,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->sender->name),
            replyTo: [
                new Address($this->replyToAddress, $this->sender->name),
            ],
            subject: $this->emailSubject,
            using: [
                function (Email $message): void {
                    $message->getHeaders()->addIdHeader('Message-ID', $this->messageId);
                },
            ],
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'mail.lead-message',
            text: 'mail.lead-message-text',
        );
    }
}
