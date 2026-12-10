<?php

namespace Tests\Unit\Support;

use App\Support\CsvFormula;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CsvFormulaTest extends TestCase
{
    #[DataProvider('cells')]
    public function test_formula_prefixes(string $input, string $expected): void
    {
        $this->assertSame($expected, CsvFormula::cell($input));
    }

    public function test_a_row_prefixes_only_formula_cells(): void
    {
        $this->assertSame(
            ['Ada', "'=HYPERLINK(\"x\")", '12'],
            CsvFormula::row(['Ada', '=HYPERLINK("x")', 12]),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cells(): array
    {
        return [
            'equals' => ['=1+1', "'=1+1"],
            'plus number' => ['+1', '+1'],
            'minus number' => ['-12.50', '-12.50'],
            'plus command' => ['+cmd', "'+cmd"],
            'minus command' => ['-1+cmd', "'-1+cmd"],
            'at' => ['@cmd', "'@cmd"],
            'tab' => ["\tcmd", "'\tcmd"],
            'return' => ["\rcmd", "'\rcmd"],
            'plain' => ['Ada Agent', 'Ada Agent'],
        ];
    }
}
