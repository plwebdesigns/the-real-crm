<?php

namespace App\Support;

use App\Enums\LeadActivityType;
use App\Enums\SaleType;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

class LeadRowCompiler
{
    /**
     * @param  array<string, string>  $record
     * @param  list<string>  $headers
     * @param  array<string, string>  $mapping
     * @param  array<string, LeadStatus>  $statuses
     * @param  array<string, LeadSource>  $sources
     */
    public function compile(
        array $record,
        array $headers,
        array $mapping,
        LeadStatus $defaultStatus,
        LeadSource $defaultSource,
        array $statuses,
        array $sources,
    ): CompiledLeadRow {
        $errors = [];
        $warnings = [];
        $scalars = $this->scalars($record, $headers, $mapping);
        $names = $this->names($scalars, $errors);
        $email = $this->email($scalars['email'] ?? null, $errors);
        $phone = $this->phone($scalars['phone'] ?? null, $errors);

        if ($email === null && $phone === null && ! $this->hasError($errors, 'Email is not valid.') && ! $this->hasError($errors, 'Phone has no digits.')) {
            $errors[] = 'Enter an email or a phone number.';
        }

        $type = $this->type($scalars['type'] ?? null, $errors);
        $status = $this->lookup($scalars['status'] ?? null, $statuses, $defaultStatus, 'Status', $errors);
        $source = $this->lookup($scalars['source'] ?? null, $sources, $defaultSource, 'Source', $errors);
        $createdAt = $this->date($scalars['date_added'] ?? null, 'Date added', $errors);
        $activityAt = $this->date($scalars['activity_happened_at'] ?? null, 'Activity date', $errors);
        $activities = $this->activities($record, $headers, $mapping, $activityAt ?? $createdAt, $warnings);

        $create = [
            'first_name' => $names['first'],
            'last_name' => $names['last'],
            'email' => $email,
            'phone' => $phone,
            'type' => $type['value'],
            'lead_status_id' => $status['id'],
            'lead_source_id' => $source['id'],
        ];
        $update = [];

        if ($names['first'] !== '') {
            $update['first_name'] = $names['first'];
        }

        if ($names['last'] !== '') {
            $update['last_name'] = $names['last'];
        }

        if ($email !== null) {
            $update['email'] = $email;
        }

        if ($phone !== null) {
            $update['phone'] = $phone;
        }

        if ($type['explicit']) {
            $update['type'] = $type['value'];
        }

        if ($status['explicit'] && $status['id'] !== null) {
            $update['lead_status_id'] = $status['id'];
        }

        if ($source['explicit'] && $source['id'] !== null) {
            $update['lead_source_id'] = $source['id'];
        }

        foreach ([
            'property_location' => 'location',
            'property_type' => 'property_type',
            'price_range' => 'price_range',
        ] as $target => $column) {
            if (! array_key_exists($target, $scalars)) {
                continue;
            }

            $value = $this->bounded($scalars[$target], 255, (string) LeadImportFields::TARGETS[$target], $errors);

            if ($value === '') {
                continue;
            }

            $create[$column] = $value;
            $update[$column] = $value;
        }

        if (array_key_exists('bedrooms', $scalars) && $scalars['bedrooms'] !== '') {
            $bedrooms = $this->bedrooms($scalars['bedrooms'], $errors);
            $create['bedrooms'] = $bedrooms;
            $update['bedrooms'] = $bedrooms;
        }

        if (array_key_exists('bathrooms', $scalars) && $scalars['bathrooms'] !== '') {
            $bathrooms = $this->bathrooms($scalars['bathrooms'], $errors);
            $create['bathrooms'] = $bathrooms;
            $update['bathrooms'] = $bathrooms;
        }

        foreach (['garage', 'pool'] as $flag) {
            if (! array_key_exists($flag, $scalars) || $scalars[$flag] === '') {
                continue;
            }

            $parsed = $this->boolean($scalars[$flag], (string) LeadImportFields::TARGETS[$flag], $errors);
            $create[$flag] = $parsed;
            $update[$flag] = $parsed;
        }

        if (array_key_exists('notes', $scalars) && trim($scalars['notes']) !== '') {
            $notes = trim($scalars['notes']);

            if (mb_strlen($notes) > FreeText::MAX_LENGTH) {
                $notes = mb_substr($notes, 0, FreeText::MAX_LENGTH);
                $warnings[] = 'Summary notes were shortened to '.FreeText::MAX_LENGTH.' characters.';
            }

            $create['notes'] = $notes;
            $update['notes'] = $notes;
        }

        if ($createdAt instanceof CarbonInterface) {
            $create['created_at'] = $createdAt;
            $update['created_at'] = $createdAt;
        }

        $externalId = null;

        if (array_key_exists('external_id', $scalars) && trim($scalars['external_id']) !== '') {
            $externalId = $this->bounded(trim($scalars['external_id']), 255, 'External id', $errors);
        }

        $valid = $errors === []
            && $names['first'] !== ''
            && $names['last'] !== ''
            && ($email !== null || $phone !== null);

        return new CompiledLeadRow(
            valid: $valid,
            errors: $errors,
            warnings: $warnings,
            createAttributes: $create,
            updateAttributes: $update,
            email: $email,
            phone: $phone,
            agentMapped: array_key_exists('agent', $scalars),
            agentValue: trim($scalars['agent'] ?? ''),
            activities: $activities,
            externalId: $externalId === '' ? null : $externalId,
        );
    }

    /**
     * @param  iterable<LeadStatus|LeadSource>  $rows
     * @return array<string, LeadStatus|LeadSource>
     */
    public function indexLookups(iterable $rows): array
    {
        $index = [];

        foreach ($rows as $row) {
            $index[Str::lower(trim($row->name))] = $row;
            $index[Str::lower(trim($row->slug))] = $row;
        }

        return $index;
    }

    /**
     * @param  array<string, string>  $record
     * @param  list<string>  $headers
     * @param  array<string, string>  $mapping
     * @return array<string, string>
     */
    private function scalars(array $record, array $headers, array $mapping): array
    {
        $scalars = [];

        foreach ($headers as $header) {
            $target = $mapping[$header] ?? null;

            if (! is_string($target) || ! LeadImportFields::isTarget($target)) {
                continue;
            }

            if (LeadImportFields::activityType($target) instanceof LeadActivityType) {
                continue;
            }

            $value = trim((string) ($record[$header] ?? ''));

            if (! array_key_exists($target, $scalars) || $scalars[$target] === '') {
                $scalars[$target] = $value;
            }
        }

        return $scalars;
    }

    /**
     * @param  array<string, string>  $scalars
     * @param  list<string>  $errors
     * @return array{first: string, last: string}
     */
    private function names(array $scalars, array &$errors): array
    {
        $first = $scalars['first_name'] ?? '';
        $last = $scalars['last_name'] ?? '';
        $full = $scalars['full_name'] ?? '';

        if ($full !== '' && ($first === '' || $last === '')) {
            $split = $this->splitName($full);

            if ($split === null && $first === '' && $last === '') {
                $errors[] = 'Enter a first and last name. A single name cannot be split.';
            } elseif (is_array($split)) {
                $first = $first !== '' ? $first : $split[0];
                $last = $last !== '' ? $last : $split[1];
            }
        }

        if ($first === '' || $last === '') {
            $errors[] = 'First name and last name are required.';
        }

        $first = $this->bounded($first, 255, 'First name', $errors);
        $last = $this->bounded($last, 255, 'Last name', $errors);

        return ['first' => $first, 'last' => $last];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function splitName(string $name): ?array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if (! str_contains($name, ' ')) {
            return null;
        }

        [$first, $last] = explode(' ', $name, 2);
        $last = trim($last);

        if ($first === '' || $last === '') {
            return null;
        }

        return [$first, $last];
    }

    /**
     * @param  list<string>  $errors
     */
    private function email(?string $value, array &$errors): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (mb_strlen($value) > 255 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Email is not valid.';

            return null;
        }

        return $value;
    }

    /**
     * @param  list<string>  $errors
     */
    private function phone(?string $value, array &$errors): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (Lead::normalizePhone($value) === null) {
            $errors[] = 'Phone has no digits.';

            return null;
        }

        if (mb_strlen($value) > 255) {
            $errors[] = 'Phone is longer than 255 characters.';

            return null;
        }

        return $value;
    }

    /**
     * @param  list<string>  $errors
     * @return array{value: SaleType, explicit: bool}
     */
    private function type(?string $value, array &$errors): array
    {
        if ($value === null || $value === '') {
            return ['value' => SaleType::Buyer, 'explicit' => false];
        }

        $key = Str::lower($value);
        $key = match ($key) {
            'renter' => 'rental',
            'vendor', 'agent' => 'other',
            default => $key,
        };
        $type = SaleType::tryFrom($key);

        if (! $type instanceof SaleType) {
            $errors[] = "Type \"{$value}\" is not buyer, seller, rental, or other.";

            return ['value' => SaleType::Buyer, 'explicit' => true];
        }

        return ['value' => $type, 'explicit' => true];
    }

    /**
     * @param  array<string, LeadStatus|LeadSource>  $index
     * @param  list<string>  $errors
     * @return array{id: int|null, explicit: bool}
     */
    private function lookup(?string $value, array $index, LeadStatus|LeadSource $default, string $label, array &$errors): array
    {
        if ($value === null || $value === '') {
            return ['id' => (int) $default->getKey(), 'explicit' => false];
        }

        $match = $index[Str::lower($value)] ?? null;

        if (! $match instanceof LeadStatus && ! $match instanceof LeadSource) {
            $errors[] = "{$label} \"{$value}\" does not match one of ours. Blank cells use the default. Unknown names are not created.";

            return ['id' => null, 'explicit' => true];
        }

        return ['id' => (int) $match->getKey(), 'explicit' => true];
    }

    /**
     * @param  list<string>  $errors
     */
    private function date(?string $value, string $label, array &$errors): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        foreach (['Y-m-d', 'Y-m-d H:i:s', 'Y-m-d H:i', 'm/d/Y', 'n/j/Y', 'm/d/Y H:i', 'm/d/Y g:i A', 'n/j/Y g:i A', 'm/d/y', 'M j, Y'] as $format) {
            $parsed = CarbonImmutable::createFromFormat('!'.$format, $value);

            if (! $parsed instanceof CarbonImmutable) {
                continue;
            }

            $dateErrors = CarbonImmutable::getLastErrors();

            if (($dateErrors['warning_count'] ?? 0) === 0 && ($dateErrors['error_count'] ?? 0) === 0) {
                return $parsed;
            }
        }

        $errors[] = "{$label} \"{$value}\" is not a date this import understands.";

        return null;
    }

    /**
     * @param  array<string, string>  $record
     * @param  list<string>  $headers
     * @param  array<string, string>  $mapping
     * @param  list<string>  $warnings
     * @return list<array{type: LeadActivityType, body: string, happened_at: CarbonImmutable|null}>
     */
    private function activities(array $record, array $headers, array $mapping, ?CarbonImmutable $happenedAt, array &$warnings): array
    {
        $activities = [];

        foreach ($headers as $header) {
            $target = $mapping[$header] ?? null;

            if (! is_string($target)) {
                continue;
            }

            $type = LeadImportFields::activityType($target);

            if (! $type instanceof LeadActivityType) {
                continue;
            }

            $cell = trim((string) ($record[$header] ?? ''));

            if ($cell === '') {
                continue;
            }

            foreach ($this->splitActivity($cell) as $body) {
                if (mb_strlen($body) > FreeText::MAX_LENGTH) {
                    $body = mb_substr($body, 0, FreeText::MAX_LENGTH);
                    $warnings[] = 'An activity was shortened to '.FreeText::MAX_LENGTH.' characters.';
                }

                $activities[] = [
                    'type' => $type,
                    'body' => $body,
                    'happened_at' => $happenedAt,
                ];
            }
        }

        return $activities;
    }

    /**
     * @return list<string>
     */
    private function splitActivity(string $cell): array
    {
        $parts = preg_split("/(?:\r\n|\n)[ \t]*(?:\r\n|\n)/", $cell) ?: [$cell];
        $bodies = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part !== '') {
                $bodies[] = $part;
            }
        }

        return $bodies === [] ? [$cell] : $bodies;
    }

    /**
     * @param  list<string>  $errors
     */
    private function bedrooms(string $value, array &$errors): ?int
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            $errors[] = 'Bedrooms must be a whole number.';

            return null;
        }

        $number = (int) $value;

        if ($number > 255) {
            $errors[] = 'Bedrooms must be 255 or less.';

            return null;
        }

        return $number;
    }

    /**
     * @param  list<string>  $errors
     */
    private function bathrooms(string $value, array &$errors): ?string
    {
        if (! is_numeric($value)) {
            $errors[] = 'Bathrooms must be a number.';

            return null;
        }

        $number = (float) $value;

        if ($number < 0 || $number > 99.9) {
            $errors[] = 'Bathrooms must be between 0 and 99.9.';

            return null;
        }

        return number_format($number, 1, '.', '');
    }

    /**
     * @param  list<string>  $errors
     */
    private function boolean(string $value, string $label, array &$errors): ?bool
    {
        return match (Str::lower($value)) {
            '1', 'true', 'yes', 'y' => true,
            '0', 'false', 'no', 'n' => false,
            default => $this->booleanError($label, $value, $errors),
        };
    }

    /**
     * @param  list<string>  $errors
     */
    private function booleanError(string $label, string $value, array &$errors): null
    {
        $errors[] = "{$label} \"{$value}\" must be yes or no.";

        return null;
    }

    /**
     * @param  list<string>  $errors
     */
    private function bounded(string $value, int $max, string $label, array &$errors): string
    {
        if (mb_strlen($value) > $max) {
            $errors[] = "{$label} is longer than {$max} characters.";
        }

        return $value;
    }

    /**
     * @param  list<string>  $errors
     */
    private function hasError(array $errors, string $message): bool
    {
        return in_array($message, $errors, true);
    }
}
