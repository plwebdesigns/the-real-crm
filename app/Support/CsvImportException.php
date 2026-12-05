<?php

namespace App\Support;

use RuntimeException;

class CsvImportException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $ambiguousDelimiter = false,
    ) {
        parent::__construct($message);
    }
}
