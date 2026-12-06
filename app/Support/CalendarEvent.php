<?php

namespace App\Support;

final class CalendarEvent
{
    public const string ExpectedClose = 'expected_close';

    public const string Closed = 'closed';

    public const string Milestone = 'milestone';

    public const string Showing = 'showing';

    public function __construct(
        public string $date,
        public string $time,
        public string $kind,
        public string $title,
        public string $url,
        public bool $overdue,
    ) {}
}
