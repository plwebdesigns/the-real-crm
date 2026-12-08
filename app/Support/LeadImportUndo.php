<?php

namespace App\Support;

use App\Enums\ActionPlanEndReason;
use App\Enums\AuditEvent;
use App\Enums\LeadImportRowOutcome;
use App\Enums\LeadImportStatus;
use App\Models\ActionPlanEnrollment;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadImport;
use App\Models\LeadImportRow;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\Cache;

class LeadImportUndo
{
    public function __construct(private ActionPlanEnroller $enroller) {}

    public function undo(LeadImport $import): void
    {
        Cache::lock('lead-import-undo:'.$import->id, 120)->block(5, function () use ($import): void {
            $import->refresh();

            if ($import->status !== LeadImportStatus::Completed) {
                return;
            }

            $notes = [];

            $this->enroller->withoutAutomaticEnrollment(function () use ($import, &$notes): void {
                $import->rows()
                    ->orderByDesc('row_number')
                    ->orderByDesc('id')
                    ->get()
                    ->each(function (LeadImportRow $row) use (&$notes): void {
                        $note = $this->undoRow($row);

                        if ($note !== null) {
                            $notes[] = $note;
                            $row->forceFill(['undo_note' => $note])->save();
                        }
                    });
            });

            $options = $import->options ?? [];
            $options['undo_notes'] = $notes;
            $import->forceFill([
                'status' => LeadImportStatus::Undone,
                'undone_at' => now(),
                'options' => $options,
            ])->save();

            $actor = auth()->user();

            app(AuditLogger::class)->record(
                AuditEvent::ImportUndone,
                $import,
                metadata: [
                    'filename' => $import->original_filename,
                    'notes' => count($notes),
                ],
                actor: $actor instanceof User ? $actor : $import->user,
                locationId: $import->location_id,
            );
        });
    }

    private function undoRow(LeadImportRow $row): ?string
    {
        $lead = Lead::withTrashed()->find($row->lead_id);

        if (! $lead instanceof Lead) {
            return "Row {$row->row_number} had no lead left to undo.";
        }

        $snapshot = $row->snapshot ?? [];
        $activityIds = array_map('intval', $snapshot['activity_ids'] ?? []);
        $enrollmentIds = array_map('intval', $snapshot['enrollment_ids'] ?? []);

        $this->endEnrollments($lead, $enrollmentIds);
        $this->deleteActivities($lead, $activityIds);

        if ($row->outcome === LeadImportRowOutcome::Created) {
            if ($this->hasSale($lead)) {
                return "{$lead->full_name} could not be undone (has a sale).";
            }

            $lead->delete();

            return null;
        }

        if ($row->outcome !== LeadImportRowOutcome::Updated) {
            return null;
        }

        $skipped = $this->revertFields($lead, $snapshot);
        $agentNote = $this->revertAgents($lead, $snapshot);
        $lead->refresh();

        $messages = [];

        foreach ($skipped as $field) {
            $messages[] = "Left {$field} on {$lead->full_name} because it changed after the import.";
        }

        if ($agentNote !== null) {
            $messages[] = $agentNote;
        }

        if (($snapshot['was_trashed'] ?? false) === true) {
            if ($this->hasSale($lead)) {
                $messages[] = "{$lead->full_name} was restored by the import and now has a sale, so it stayed active.";
            } elseif ($lead->activities()->exists()) {
                $messages[] = "{$lead->full_name} was restored by the import and has newer activity, so it stayed active.";
            } else {
                $lead->delete();
            }
        }

        return $messages === [] ? null : implode(' ', $messages);
    }

    /**
     * @param  list<int>  $enrollmentIds
     */
    private function endEnrollments(Lead $lead, array $enrollmentIds): void
    {
        if ($enrollmentIds === []) {
            return;
        }

        ActionPlanEnrollment::query()
            ->where('lead_id', $lead->id)
            ->whereIn('id', $enrollmentIds)
            ->orderBy('id')
            ->get()
            ->each(fn (ActionPlanEnrollment $enrollment) => $this->enroller->end($enrollment, ActionPlanEndReason::Manual));
    }

    /**
     * @param  list<int>  $activityIds
     */
    private function deleteActivities(Lead $lead, array $activityIds): void
    {
        if ($activityIds === []) {
            return;
        }

        LeadActivity::query()
            ->where('lead_id', $lead->id)
            ->whereIn('id', $activityIds)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return list<string>
     */
    private function revertFields(Lead $lead, array $snapshot): array
    {
        $before = is_array($snapshot['before'] ?? null) ? $snapshot['before'] : [];
        $after = is_array($snapshot['after'] ?? null) ? $snapshot['after'] : [];
        $skipped = [];

        foreach ($before as $field => $previous) {
            if (! is_string($field)) {
                continue;
            }

            $current = LeadImportSnapshot::value($field, $lead->getAttribute($field));
            $applied = $after[$field] ?? null;

            if ($current !== $applied) {
                $skipped[] = $field;

                continue;
            }

            if ($field === 'created_at') {
                $lead->created_at = $previous;
            } else {
                $lead->setAttribute($field, $previous);
            }
        }

        if ($lead->isDirty()) {
            $lead->save();
        }

        return $skipped;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function revertAgents(Lead $lead, array $snapshot): ?string
    {
        $before = array_map('intval', $snapshot['agents_before'] ?? []);
        $added = array_map('intval', $snapshot['agents_added'] ?? []);
        sort($before);
        sort($added);

        if ($added === []) {
            return null;
        }

        $current = $lead->agents()->orderBy('users.id')->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();
        sort($current);
        $expected = array_values(array_unique([...$before, ...$added]));
        sort($expected);

        if ($current === $before) {
            return null;
        }

        if ($current === $expected) {
            $lead->agents()->detach($added);

            return null;
        }

        return "Left the agents on {$lead->full_name} because the assignment changed after the import.";
    }

    private function hasSale(Lead $lead): bool
    {
        return $lead->sale()->withoutGlobalScope('lead_not_trashed')->exists();
    }
}
