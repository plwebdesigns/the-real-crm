<?php

namespace App\Support\Api;

use App\Models\Lead;

final class LeadWriteResult
{
    public function __construct(
        public ?Lead $lead,
        public int $status,
        public bool $duplicate,
        public bool $visible,
    ) {}
}
