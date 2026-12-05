<?php

namespace App\Policies;

use App\Policies\Concerns\AllowsFirmLookupReaders;

class LeadStatusPolicy
{
    use AllowsFirmLookupReaders;
}
