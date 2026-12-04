<?php

namespace App\Policies;

use App\Policies\Concerns\AllowsSuperAdministrators;

class LeadStatusPolicy
{
    use AllowsSuperAdministrators;
}
