<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\User;
use Closure;
use Illuminate\Support\HtmlString;

/**
 * Replaces the merge tokens an agent can put in a lead email.
 *
 * The button row and the renderer both read {@see self::definitions()},
 * so a new field is one entry.
 *
 * Unknown tokens are left in place so a typo stays visible in the preview.
 */
final class LeadEmailMerge
{
    /**
     * @return array<string, string> token => button label
     */
    public static function fields(): array
    {
        $fields = [];

        foreach (self::definitions() as $token => $definition) {
            $fields[$token] = $definition['label'];
        }

        return $fields;
    }

    public static function buttonRow(): HtmlString
    {
        return new HtmlString(view('filament.forms.merge-field-buttons')->render());
    }

    public function apply(string $template, Lead $lead, User $agent): string
    {
        return strtr($template, $this->values($lead, $agent));
    }

    /**
     * @return array<string, string>
     */
    public function values(Lead $lead, User $agent): array
    {
        $values = [];

        foreach (self::definitions() as $token => $definition) {
            $values[$token] = ($definition['resolve'])($lead, $agent);
        }

        return $values;
    }

    /**
     * @return array<string, array{label: string, resolve: Closure(Lead, User): string}>
     */
    private static function definitions(): array
    {
        return [
            '{first_name}' => [
                'label' => 'First name',
                'resolve' => fn (Lead $lead, User $agent): string => (string) $lead->first_name,
            ],
            '{agent_name}' => [
                'label' => 'Agent name',
                'resolve' => fn (Lead $lead, User $agent): string => $agent->name,
            ],
            '{property_location}' => [
                'label' => 'Property location',
                'resolve' => fn (Lead $lead, User $agent): string => (string) ($lead->location ?? ''),
            ],
        ];
    }
}
