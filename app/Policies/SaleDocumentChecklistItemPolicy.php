<?php

namespace App\Policies;

use App\Policies\Concerns\AllowsFirmLookupReaders;

class SaleDocumentChecklistItemPolicy
{
    use AllowsFirmLookupReaders;
}
