<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadSource;
use App\Models\LeadStatus;

class LeadImportPreview
{
    public function __construct(
        private CsvTableReader $reader,
        private LeadRowCompiler $compiler,
    ) {}

    /**
     * Read the whole file without writing leads.
     *
     * @param  array<string, string>  $mapping
     * @return array{
     *     valid: int,
     *     invalid: int,
     *     duplicate: int,
     *     duplicate_trashed: int,
     *     issues: list<array{row: int, message: string}>,
     *     sample: list<array{row: int, name: string, email: string, phone: string, result: string, detail: string}>
     * }
     */
    public function summarize(LeadImport $import, array $mapping): array
    {
        $import->load(['defaultStatus', 'defaultSource']);
        $table = $this->reader->readImport($import);
        $statuses = $this->compiler->indexLookups(LeadStatus::query()->orderBy('id')->get());
        $sources = $this->compiler->indexLookups(LeadSource::query()->orderBy('id')->get());
        $defaultStatus = $import->defaultStatus;
        $defaultSource = $import->defaultSource;

        if (! $defaultStatus instanceof LeadStatus || ! $defaultSource instanceof LeadSource) {
            throw new CsvImportException('Choose a default status and source before previewing.');
        }

        $counts = [
            'valid' => 0,
            'invalid' => 0,
            'duplicate' => 0,
            'duplicate_trashed' => 0,
        ];
        $issues = [];
        $sample = [];
        $seenEmails = [];
        $seenPhones = [];

        foreach ($table->rows as $index => $record) {
            $rowNumber = $index + 1;
            $compiled = $this->compiler->compile(
                $record,
                $table->headers,
                $mapping,
                $defaultStatus,
                $defaultSource,
                $statuses,
                $sources,
            );

            if (! $compiled->valid) {
                $counts['invalid']++;
                $detail = implode(' ', $compiled->errors);
                $result = 'Invalid';

                if (count($issues) < 50) {
                    $issues[] = ['row' => $rowNumber, 'message' => $detail];
                }
            } else {
                $email = Lead::normalizeEmail($compiled->email);
                $phone = Lead::normalizePhone($compiled->phone);
                $match = Lead::findDuplicateInOffice((int) $import->location_id, $compiled->email, $compiled->phone);
                $inFile = ! $match instanceof Lead && (
                    ($email !== null && isset($seenEmails[$email]))
                    || ($phone !== null && isset($seenPhones[$phone]))
                );

                if ($match instanceof Lead || $inFile) {
                    $trashed = $match instanceof Lead && $match->trashed();

                    if ($trashed) {
                        $counts['duplicate_trashed']++;
                        $result = 'Duplicate (in trash)';
                        $detail = 'duplicate_trashed';
                    } else {
                        $counts['duplicate']++;
                        $result = 'Duplicate';
                        $detail = 'duplicate';
                    }
                } else {
                    $counts['valid']++;
                    $result = 'Ready';
                    $detail = '';

                    if ($email !== null) {
                        $seenEmails[$email] = true;
                    }

                    if ($phone !== null) {
                        $seenPhones[$phone] = true;
                    }
                }
            }

            if (count($sample) < 20) {
                $sample[] = [
                    'row' => $rowNumber,
                    'name' => trim(($compiled->createAttributes['first_name'] ?? '').' '.($compiled->createAttributes['last_name'] ?? '')),
                    'email' => (string) ($compiled->email ?? ''),
                    'phone' => (string) ($compiled->phone ?? ''),
                    'result' => $result,
                    'detail' => $detail,
                ];
            }
        }

        return [
            ...$counts,
            'issues' => $issues,
            'sample' => $sample,
        ];
    }
}
