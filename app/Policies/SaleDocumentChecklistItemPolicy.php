<?php

namespace App\Policies;

use App\Policies\Concerns\AllowsAdministrators;

class SaleDocumentChecklistItemPolicy
{
    use AllowsAdministrators;
}
