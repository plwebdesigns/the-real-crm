<?php

namespace App\Support;

use App\Enums\LeadActivityDirection;
use App\Enums\LeadActivityType;
use App\Enums\TaskType;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Task;
use App\Models\User;
use App\Notifications\LeadReplied;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

final class RecordInboundLeadEmail
{
    public function messageIdFrom(Request $request): ?string
    {
        $candidates = [
            $request->input('Message-Id'),
            $request->input('Message-ID'),
            $request->input('message-id'),
        ];

        $headers = $request->input('message-headers');

        if (is_string($headers)) {
            $decoded = json_decode($headers, true);

            if (is_array($decoded)) {
                foreach ($decoded as $header) {
                    if (! is_array($header) || count($header) < 2) {
                        continue;
                    }

                    if (strcasecmp((string) $header[0], 'Message-Id') === 0) {
                        $candidates[] = $header[1];
                    }
                }
            }
        }

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $normalized = $this->normalizeMessageId($candidate);

            if ($normalized !== '') {
                return $normalized;
            }
        }

        return null;
    }

    public function alreadyStored(string $messageId): bool
    {
        return LeadActivity::query()
            ->where('type', LeadActivityType::Email)
            ->where('meta->message_id', $messageId)
            ->exists();
    }

    public function store(Request $request, string $messageId): void
    {
        $token = $this->replyToken($request);

        if ($token === null) {
            return;
        }

        $lead = Lead::withTrashed()->where('reply_token', $token)->first();

        if (! $lead instanceof Lead) {
            return;
        }

        $subject = $this->subject($request);
        $body = $this->body($request);

        if ($body === '') {
            $body = $subject !== '' ? $subject : '(empty message)';
        }

        $activity = $lead->activities()->create([
            'user_id' => null,
            'type' => LeadActivityType::Email,
            'direction' => LeadActivityDirection::In,
            'body' => $body,
            'happened_at' => now(),
            'meta' => [
                'subject' => $subject,
                'message_id' => $messageId,
                'status' => 'received',
            ],
        ]);

        $this->notify($lead, $activity);
    }

    private function notify(Lead $lead, LeadActivity $activity): void
    {
        $assigneeIds = Task::query()
            ->whereBelongsTo($lead)
            ->open()
            ->where('type', TaskType::Email)
            ->whereNotNull('user_id')
            ->pluck('user_id');

        $users = User::query()
            ->whereIn('id', $assigneeIds)
            ->whereNull('deactivated_at')
            ->get();

        if ($users->isEmpty()) {
            return;
        }

        Notification::send($users, new LeadReplied($lead, $activity));
    }

    private function replyToken(Request $request): ?string
    {
        foreach (['recipient', 'To', 'to'] as $key) {
            $value = $request->input($key);

            if (! is_string($value)) {
                continue;
            }

            if (preg_match('/lead-([a-z0-9]{16,})@/i', $value, $matches) === 1) {
                return Str::lower($matches[1]);
            }
        }

        return null;
    }

    private function subject(Request $request): string
    {
        $subject = $request->input('subject');

        if (! is_string($subject)) {
            return '';
        }

        return Str::limit(trim($subject), 998, '');
    }

    private function body(Request $request): string
    {
        foreach (['stripped-text', 'body-plain', 'stripped-html', 'body-html'] as $key) {
            $value = $request->input($key);

            if (is_string($value) && trim($value) !== '') {
                return $this->plain($value);
            }
        }

        return '';
    }

    private function plain(string $value): string
    {
        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]*\r\n|\r|\n/", "\n", $text) ?? $text;
        $text = trim($text);

        return Str::limit($text, FreeText::MAX_LENGTH, '');
    }

    private function normalizeMessageId(string $messageId): string
    {
        $messageId = trim($messageId);

        if (str_starts_with($messageId, '<') && str_ends_with($messageId, '>')) {
            $messageId = substr($messageId, 1, -1);
        }

        return trim($messageId);
    }
}
