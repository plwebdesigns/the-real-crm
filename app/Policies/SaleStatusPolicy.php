<?php

namespace App\Policies;

use App\Policies\Concerns\AllowsSuperAdministrators;

class SaleStatusPolicy
{
    use AllowsSuperAdministrators;
}
