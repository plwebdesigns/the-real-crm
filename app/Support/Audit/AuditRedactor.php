<?php

namespace App\Support\Audit;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Carbon;

final class AuditRedactor
{
    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function redact(array $changes): array
    {
        $redacted = config('audit.redacted_attributes', []);
        $omitted = config('audit.omitted_text_attributes', []);
        $ignored = config('audit.ignored_attributes', []);
        $clean = [];

        foreach ($changes as $field => $pair) {
            if (! is_string($field) || in_array($field, $ignored, true)) {
                continue;
            }

            $old = $pair['old'] ?? null;
            $new = $pair['new'] ?? null;

            if ($this->same($old, $new)) {
                continue;
            }

            if (in_array($field, $redacted, true)) {
                $clean[$field] = [
                    'old' => $old === null || $old === '' ? null : '[redacted]',
                    'new' => $new === null || $new === '' ? null : '[changed]',
                ];

                continue;
            }

            if (in_array($field, $omitted, true)) {
                $clean[$field] = [
                    'old' => '[changed]',
                    'new' => '[changed]',
                ];

                continue;
            }

            $clean[$field] = [
                'old' => $this->normalize($old),
                'new' => $this->normalize($new),
            ];
        }

        return $clean;
    }

    private function same(mixed $old, mixed $new): bool
    {
        return $this->normalize($old) === $this->normalize($new);
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value instanceof Carbon ? $value : Carbon::parse($value))->toIso8601String();
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalize($item);
            }

            return $normalized;
        }

        if (is_string($value)) {
            $limit = max(1, (int) config('audit.text_limit', 500));

            if (strlen($value) > $limit) {
                return substr($value, 0, $limit);
            }
        }

        if (is_object($value)) {
            return null;
        }

        return $value;
    }
}
