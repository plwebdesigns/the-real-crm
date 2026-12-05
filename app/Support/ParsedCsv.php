<?php

namespace App\Support;

class ParsedCsv
{
    /**
     * @param  list<string>  $headers
     * @param  list<array<string, string>>  $rows
     */
    public function __construct(
        public array $headers,
        public array $rows,
        public string $delimiter,
    ) {}
}
