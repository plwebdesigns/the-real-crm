<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\User;

/**
 * Replaces the merge tokens an agent can put in a lead email.
 *
 * Unknown tokens are left in place so a typo stays visible in the preview.
 */
final class LeadEmailMerge
{
    /**
     * @var array<string, string>
     */
    public const array FIELDS = [
        '{first_name}' => 'Lead first name',
        '{agent_name}' => 'Your name',
        '{property_location}' => 'Property location',
    ];

    public function apply(string $template, Lead $lead, User $agent): string
    {
        return strtr($template, [
            '{first_name}' => (string) $lead->first_name,
            '{agent_name}' => $agent->name,
            '{property_location}' => (string) ($lead->location ?? ''),
        ]);
    }
}
