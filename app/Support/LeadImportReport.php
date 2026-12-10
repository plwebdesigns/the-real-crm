<?php

namespace App\Support;

use App\Models\LeadImport;
use App\Models\LeadImportRow;
use League\Csv\Writer;
use Throwable;

class LeadImportReport
{
    public function __construct(private CsvTableReader $reader) {}

    public function csv(LeadImport $import): string
    {
        $writer = Writer::createFromString();
        $writer->setEscape('');

        try {
            $table = $this->reader->readImport($import);
        } catch (Throwable) {
            $table = null;
        }

        $headers = $table instanceof ParsedCsv ? $table->headers : [];
        $writer->insertOne(['row_number', 'outcome', 'reason', 'warnings', ...$headers]);

        $records = [];

        if ($table instanceof ParsedCsv) {
            foreach ($table->rows as $index => $record) {
                $records[$index + 1] = $record;
            }
        }

        $import->rows()
            ->orderBy('row_number')
            ->orderBy('id')
            ->get()
            ->each(function (LeadImportRow $row) use ($writer, $headers, $records): void {
                $record = $records[$row->row_number] ?? [];
                $cells = [];

                foreach ($headers as $header) {
                    $cells[] = $record[$header] ?? '';
                }

                $writer->insertOne(CsvFormula::row([
                    $row->row_number,
                    $row->outcome->value,
                    (string) $row->reason,
                    implode('; ', $row->warnings ?? []),
                    ...$cells,
                ]));
            });

        return $writer->toString();
    }
}
