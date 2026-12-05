<?php

namespace App\Support;

use App\Models\LeadImport;
use Illuminate\Support\Facades\Storage;
use League\Csv\Info;
use League\Csv\Reader;
use League\Csv\SyntaxError;
use Throwable;

class CsvTableReader
{
    public const int MAX_BYTES = 10 * 1024 * 1024;

    public const int MAX_ROWS = 10000;

    /**
     * @throws CsvImportException
     */
    public function readImport(LeadImport $import): ParsedCsv
    {
        $contents = Storage::disk('local')->get($import->stored_path);

        if (! is_string($contents)) {
            throw new CsvImportException('The uploaded file is no longer available.');
        }

        return $this->parseString($contents, $import->delimiter);
    }

    /**
     * @throws CsvImportException
     */
    public function parseString(string $contents, ?string $delimiter = null): ParsedCsv
    {
        if (str_starts_with($contents, "PK\x03\x04") || str_starts_with($contents, "\xD0\xCF\x11\xE0")) {
            throw new CsvImportException('Upload a CSV file. Excel workbooks need to be saved as CSV first.');
        }

        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        if (strlen($contents) > self::MAX_BYTES) {
            throw new CsvImportException('The file is larger than 10 MB. Split it and import the pieces.');
        }

        if ($contents === '' || ! mb_check_encoding($contents, 'UTF-8')) {
            throw new CsvImportException('The file needs to be a UTF-8 CSV with a header row.');
        }

        $reader = Reader::createFromString($contents);
        $reader->setEscape('');
        $reader->skipInputBOM();

        $chosen = $delimiter ?? $this->detectDelimiter($reader);

        try {
            $reader->setDelimiter($chosen);
            $reader->setHeaderOffset(0);
            $headers = array_map(fn (string $header): string => trim($header), $reader->getHeader());
        } catch (SyntaxError $exception) {
            throw $this->headerException($exception);
        }

        if ($headers === [] || $headers === ['']) {
            throw new CsvImportException('The file needs a header row.');
        }

        foreach ($headers as $header) {
            if ($header === '') {
                throw new CsvImportException('The header row has a blank column. Name every column or remove the extra comma.');
            }
        }

        $rows = [];

        try {
            foreach ($reader->getRecords() as $record) {
                if (! is_array($record)) {
                    continue;
                }

                $row = [];
                $blank = true;

                foreach ($headers as $header) {
                    $cell = $record[$header] ?? '';
                    $cell = is_scalar($cell) ? (string) $cell : '';
                    $row[$header] = $cell;

                    if (trim($cell) !== '') {
                        $blank = false;
                    }
                }

                if ($blank) {
                    continue;
                }

                $rows[] = $row;

                if (count($rows) > self::MAX_ROWS) {
                    throw new CsvImportException('The file has more than 10,000 leads. Split it and import the pieces.');
                }
            }
        } catch (CsvImportException $exception) {
            throw $exception;
        } catch (SyntaxError $exception) {
            throw $this->headerException($exception);
        } catch (Throwable) {
            throw new CsvImportException('The CSV could not be read. Check that it is a plain UTF-8 CSV.');
        }

        if ($rows === []) {
            throw new CsvImportException('The CSV has a header but no lead rows.');
        }

        return new ParsedCsv($headers, $rows, $chosen);
    }

    /**
     * @throws CsvImportException
     */
    private function detectDelimiter(Reader $reader): string
    {
        $stats = Info::getDelimiterStats($reader, [',', ';', "\t"], 25);
        arsort($stats);
        $ranked = array_keys($stats);
        $topDelimiter = (string) ($ranked[0] ?? ',');
        $top = (int) ($stats[$topDelimiter] ?? 0);
        $secondDelimiter = (string) ($ranked[1] ?? '');
        $second = $secondDelimiter === '' ? 0 : (int) ($stats[$secondDelimiter] ?? 0);

        if ($top === 0) {
            return ',';
        }

        if ($second > 0 && $second * 2 >= $top) {
            throw new CsvImportException(
                'This file could use more than one delimiter. Choose comma, semicolon, or tab and upload it again.',
                ambiguousDelimiter: true,
            );
        }

        return $topDelimiter;
    }

    private function headerException(SyntaxError $exception): CsvImportException
    {
        if ($exception->duplicateColumnNames() !== []) {
            return new CsvImportException('The header row repeats a column name. Rename the duplicates and upload the file again.');
        }

        return new CsvImportException('The file needs a header row.');
    }
}
