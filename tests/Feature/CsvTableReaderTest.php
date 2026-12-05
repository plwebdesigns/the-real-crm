<?php

namespace Tests\Feature;

use App\Support\CsvImportException;
use App\Support\CsvTableReader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CsvTableReaderTest extends TestCase
{
    public function test_quoted_commas_multiline_cells_and_a_utf8_bom_parse(): void
    {
        $csv = "\xEF\xBB\xBFFirst Name,Notes\nAda,\"Hello, world\n\nSecond block\"\n";

        $parsed = app(CsvTableReader::class)->parseString($csv);

        $this->assertSame(['First Name', 'Notes'], $parsed->headers);
        $this->assertSame(',', $parsed->delimiter);
        $this->assertSame('Ada', $parsed->rows[0]['First Name']);
        $this->assertSame("Hello, world\n\nSecond block", $parsed->rows[0]['Notes']);
    }

    public function test_a_semicolon_file_is_detected(): void
    {
        $parsed = app(CsvTableReader::class)->parseString("First Name;Email\nAda;ada@example.com\n");

        $this->assertSame(';', $parsed->delimiter);
        $this->assertSame('ada@example.com', $parsed->rows[0]['Email']);
    }

    public function test_an_ambiguous_delimiter_asks_for_a_choice(): void
    {
        $this->expectException(CsvImportException::class);
        $this->expectExceptionMessage('Choose comma, semicolon, or tab');

        app(CsvTableReader::class)->parseString("Name,City;State\nAda,Miami;FL\nGrace,Austin;TX\n");
    }

    public function test_a_chosen_delimiter_is_used_when_detection_would_be_ambiguous(): void
    {
        $parsed = app(CsvTableReader::class)->parseString("Name,City;State\nAda,Miami;FL\n", ',');

        $this->assertSame(',', $parsed->delimiter);
        $this->assertSame('Miami;FL', $parsed->rows[0]['City;State']);
    }

    public function test_a_missing_header_is_rejected(): void
    {
        $this->expectException(CsvImportException::class);
        $this->expectExceptionMessage('header');

        app(CsvTableReader::class)->parseString('');
    }

    public function test_a_workbook_is_rejected(): void
    {
        $this->expectException(CsvImportException::class);
        $this->expectExceptionMessage('Excel');

        app(CsvTableReader::class)->parseString("PK\x03\x04not a csv");
    }

    public function test_more_than_10000_rows_is_rejected(): void
    {
        $lines = ['First Name,Email'];

        for ($row = 1; $row <= 10001; $row++) {
            $lines[] = "Ada,ada{$row}@example.com";
        }

        $this->expectException(CsvImportException::class);
        $this->expectExceptionMessage('10,000');

        app(CsvTableReader::class)->parseString(implode("\n", $lines)."\n");
    }

    public function test_a_file_over_10_mb_is_rejected(): void
    {
        $this->expectException(CsvImportException::class);
        $this->expectExceptionMessage('10 MB');

        app(CsvTableReader::class)->parseString(str_repeat('a', (10 * 1024 * 1024) + 1));
    }

    #[DataProvider('sampleFiles')]
    public function test_shipped_samples_parse(string $filename): void
    {
        $parsed = app(CsvTableReader::class)->parseString((string) file_get_contents(base_path('docs/imports/'.$filename)));

        $this->assertNotEmpty($parsed->headers);
        $this->assertNotEmpty($parsed->rows);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sampleFiles(): array
    {
        return [
            'the real crm' => ['the-real-crm-leads.csv'],
            'follow up boss' => ['follow-up-boss-all-columns-sample.csv'],
            'boldtrail' => ['boldtrail-kvcore-sample.csv'],
        ];
    }
}
