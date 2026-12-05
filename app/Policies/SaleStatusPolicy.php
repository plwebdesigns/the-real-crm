<?php

namespace App\Policies;

use App\Policies\Concerns\AllowsFirmLookupReaders;

class SaleStatusPolicy
{
    use AllowsFirmLookupReaders;
}
