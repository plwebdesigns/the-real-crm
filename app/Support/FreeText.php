<?php

namespace App\Support;

/**
 * Shared ceiling for notes and activity text stored in TEXT columns.
 *
 * MySQL TEXT is 65,535 bytes, so a longer value raises a query exception
 * from the Livewire request instead of a validation error.
 */
final class FreeText
{
    public const int MAX_LENGTH = 10000;
}
