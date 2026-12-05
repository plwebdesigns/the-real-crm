<?php

namespace App\Support;

use App\Enums\LeadActivityDirection;
use App\Enums\LeadActivityType;
use App\Mail\LeadMessage;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SendLeadEmail
{
    public function __construct(
        private LeadEmailMerge $merge,
        private EmailTaskCompletion $tasks,
    ) {}

    public function refusalReason(Lead $lead): ?string
    {
        if ($lead->trashed()) {
            return 'Trashed leads cannot be emailed.';
        }

        if (blank($lead->email)) {
            return 'This lead has no email address.';
        }

        if ($lead->email_opt_out_at !== null) {
            $date = $lead->email_opt_out_at
                ->timezone((string) config('app.timezone'))
                ->format('M j, Y');

            return "This lead unsubscribed from email on {$date}.";
        }

        if (blank(config('services.mailgun.inbound_domain'))) {
            return 'Inbound email is not configured. Set MAILGUN_INBOUND_DOMAIN before sending.';
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $completeTaskIds
     */
    public function send(Lead $lead, User $sender, string $subject, string $body, array $completeTaskIds = []): LeadActivity
    {
        if (! $sender->can('sendEmail', $lead)) {
            abort(403);
        }

        $reason = $this->refusalReason($lead);

        if ($reason !== null) {
            throw ValidationException::withMessages([
                'subject' => $reason,
            ]);
        }

        $subject = $this->merge->apply($subject, $lead, $sender);
        $body = $this->merge->apply($body, $lead, $sender);

        if (Str::length($subject) > 255) {
            throw ValidationException::withMessages([
                'subject' => 'The subject may not be greater than 255 characters.',
            ]);
        }

        if (Str::length($body) > FreeText::MAX_LENGTH) {
            throw ValidationException::withMessages([
                'body' => 'The message may not be greater than '.FreeText::MAX_LENGTH.' characters.',
            ]);
        }

        $lead->ensureReplyToken();
        $messageId = (string) Str::uuid().'@'.$this->messageIdDomain();

        $activity = $lead->activities()->create([
            'user_id' => $sender->id,
            'type' => LeadActivityType::Email,
            'direction' => LeadActivityDirection::Out,
            'body' => $body,
            'happened_at' => now(),
            'meta' => [
                'subject' => $subject,
                'message_id' => $messageId,
                'status' => 'queued',
            ],
        ]);

        Mail::to($lead->email)->queue(new LeadMessage(
            lead: $lead,
            sender: $sender,
            emailSubject: $subject,
            emailBody: $body,
            messageId: $messageId,
            replyToAddress: $lead->replyToAddress(),
        ));

        $this->tasks->complete($lead, $sender, $completeTaskIds);

        return $activity;
    }

    private function messageIdDomain(): string
    {
        $from = (string) config('mail.from.address');
        $at = strrpos($from, '@');

        if ($at !== false) {
            $domain = substr($from, $at + 1);

            if ($domain !== '') {
                return $domain;
            }
        }

        return (string) config('services.mailgun.inbound_domain');
    }
}
