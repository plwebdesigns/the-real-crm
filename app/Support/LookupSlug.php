<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Decides when a lookup name may rewrite its slug.
 *
 * Slugs are stable keys: lead pipeline order, working and lost tabs,
 * closed and pending sales, and checklist document tags all match them.
 */
final class LookupSlug
{
    public static function fromName(?string $name): string
    {
        return Str::slug((string) $name);
    }

    public static function isManuallyEdited(?string $slug, ?string $name): bool
    {
        if (blank($slug)) {
            return false;
        }

        return $slug !== self::fromName($name);
    }

    public static function synced(
        ?string $name,
        ?string $slug,
        ?string $previousName,
        string $operation,
        bool $manuallyEdited,
    ): ?string {
        if (! self::shouldSync($slug, $previousName, $operation, $manuallyEdited)) {
            return $slug;
        }

        $generated = self::fromName($name);

        return $generated === '' ? $slug : $generated;
    }

    public static function shouldSync(
        ?string $slug,
        ?string $previousName,
        string $operation,
        bool $manuallyEdited,
    ): bool {
        if ($operation !== 'create' || $manuallyEdited) {
            return false;
        }

        if (blank($slug)) {
            return true;
        }

        return $slug === self::fromName($previousName);
    }
}
