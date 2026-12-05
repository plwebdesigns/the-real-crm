<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Models\EmailTemplate;
use App\Models\Lead;
use App\Models\User;
use App\Support\EmailTaskCompletion;
use App\Support\FreeText;
use App\Support\LeadEmailMerge;
use App\Support\SendLeadEmail;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class LeadEmailForm
{
    /**
     * @return array<int, Select|TextInput|Textarea|CheckboxList|TextEntry>
     */
    public static function components(Lead $lead): array
    {
        $blocked = app(SendLeadEmail::class)->refusalReason($lead) !== null;
        $tasks = app(EmailTaskCompletion::class)->optionsFor($lead);

        return [
            Select::make('email_template_id')
                ->label('Template')
                ->placeholder('Write a message')
                ->options(fn (): array => EmailTemplate::query()
                    ->where('location_id', $lead->location_id)
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all())
                ->searchable()
                ->live()
                ->visible(! $blocked)
                ->afterStateUpdated(function (Set $set, mixed $state) use ($lead): void {
                    if (! is_numeric($state)) {
                        return;
                    }

                    $template = EmailTemplate::query()
                        ->whereKey((int) $state)
                        ->where('location_id', $lead->location_id)
                        ->first();

                    if (! $template instanceof EmailTemplate) {
                        return;
                    }

                    $set('subject', $template->subject);
                    $set('body', $template->body);
                }),
            TextInput::make('subject')
                ->required()
                ->maxLength(255)
                ->live()
                ->visible(! $blocked)
                ->aboveContent(LeadEmailMerge::buttonRow()),
            Textarea::make('body')
                ->label('Message')
                ->required()
                ->rows(8)
                ->maxLength(FreeText::MAX_LENGTH)
                ->live()
                ->visible(! $blocked)
                ->aboveContent(LeadEmailMerge::buttonRow()),
            TextEntry::make('preview')
                ->label('Preview')
                ->visible(! $blocked)
                ->state(function (Get $get) use ($lead): string {
                    $user = auth()->user();

                    if (! $user instanceof User) {
                        return '';
                    }

                    $merge = app(LeadEmailMerge::class);
                    $subject = $merge->apply((string) $get('subject'), $lead, $user);
                    $body = $merge->apply((string) $get('body'), $lead, $user);

                    return trim($subject."\n\n".$body);
                }),
            CheckboxList::make('complete_task_ids')
                ->label('Mark email tasks complete')
                ->helperText('These are open email tasks from an action plan. Check a task when this message is that follow-up. Sending does not complete one on its own.')
                ->options($tasks)
                ->visible(! $blocked && $tasks !== []),
        ];
    }
}
