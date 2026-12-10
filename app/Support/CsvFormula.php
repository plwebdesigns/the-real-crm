<?php

namespace App\Support;

/**
 * Stops a spreadsheet from treating an exported cell as a formula.
 */
final class CsvFormula
{
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value)) {
            $value = json_encode($value) ?: '';
        }

        $string = (string) $value;

        if ($string === '') {
            return '';
        }

        if (is_numeric($string)) {
            return $string;
        }

        $first = $string[0];

        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$string;
        }

        return $string;
    }

    /**
     * @param  list<mixed>  $row
     * @return list<string>
     */
    public static function row(array $row): array
    {
        return array_map(self::cell(...), $row);
    }
}
