<?php

namespace App\Support;

use App\Enums\LeadActivityType;
use Carbon\CarbonImmutable;

class CompiledLeadRow
{
    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @param  array<string, mixed>  $createAttributes
     * @param  array<string, mixed>  $updateAttributes
     * @param  list<array{type: LeadActivityType, body: string, happened_at: CarbonImmutable|null}>  $activities
     */
    public function __construct(
        public bool $valid,
        public array $errors,
        public array $warnings,
        public array $createAttributes,
        public array $updateAttributes,
        public ?string $email,
        public ?string $phone,
        public bool $agentMapped,
        public string $agentValue,
        public array $activities,
        public ?string $externalId,
    ) {}
}
