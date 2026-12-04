<?php

namespace App\Mail;

use App\Enums\AnalyticsPeriod;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CommissionStatementMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /**
     * @param  array{gross: string, fee: string, net: string}  $totals
     */
    public function __construct(
        public User $agent,
        public AnalyticsPeriod $period,
        public int $saleCount,
        public array $totals,
        public string $csvContents,
        public string $csvFilename,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Commission statement · {$this->period->label()}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.commission-statement',
            with: [
                'agentName' => $this->agent->name,
                'periodLabel' => $this->period->label(),
                'periodDescription' => $this->period->description(),
                'saleCount' => $this->saleCount,
                'gross' => $this->totals['gross'],
                'fee' => $this->totals['fee'],
                'net' => $this->totals['net'],
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(
                fn (): string => $this->csvContents,
                $this->csvFilename,
            )->withMime('text/csv'),
        ];
    }
}
