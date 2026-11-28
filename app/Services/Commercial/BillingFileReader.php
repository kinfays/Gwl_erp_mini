<?php

namespace App\Services\Commercial;

use DateTimeInterface;
use Generator;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/**
 * Streams the cells of a Detailed Billing Report (xlsx) one row at a time with OpenSpout's read-only reader, so a 67,000-row x
 * 37-column file is never held in memory. It only reads: every rule about what the rows mean is BillingUploadService::analyze()'s.
 *
 * Each row comes out as ['row' => sheet row number (1-based), 'cells' => [column index => value], 'formulas' => [column index]]:
 * a value is a string, int, float, DateTimeInterface or null; a cell holding a formula is reported in `formulas` (its value
 * is never used). ONE sheet is read: the one named rptBillingDetails_ExP or, when no sheet has that name, the first sheet that is
 * not the report's "Document map" (the billing system's export puts a Document map sheet FIRST, before the data).
 */
class BillingFileReader
{
    public const EXPECTED_SHEET = 'rptBillingDetails_ExP';

    /** The navigation sheet the billing system writes before the data; never the data. */
    public const DOCUMENT_MAP_SHEET = 'Document map';

    private ?string $sheetName = null;

    /** @return Generator<int, array{row: int, cells: array<int, mixed>, formulas: list<int>}> */
    public function rows(string $path): Generator
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('The uploaded file could not be found.');
        }

        $reader = new Reader(new Options(SHOULD_FORMAT_DATES: false, SHOULD_PRESERVE_EMPTY_ROWS: true));

        try {
            $reader->open($path);

            $chosen = null;

            foreach ($reader->getSheetIterator() as $sheet) {
                if (strcasecmp(trim($sheet->getName()), self::EXPECTED_SHEET) === 0) {
                    $chosen = $sheet;

                    break;
                }

                if ($chosen === null && strcasecmp(trim($sheet->getName()), self::DOCUMENT_MAP_SHEET) !== 0) {
                    $chosen = $sheet;
                }
            }

            foreach ($chosen === null ? [] : [$chosen] as $sheet) {
                $this->sheetName = $sheet->getName();

                foreach ($sheet->getRowIterator() as $rowNumber => $row) {
                    $cells = [];
                    $formulas = [];

                    foreach ($row->cells as $index => $cell) {
                        if ($cell instanceof FormulaCell) {
                            $formulas[] = $index;
                            $cells[$index] = null;

                            continue;
                        }

                        $value = $cell->getValue();
                        $cells[$index] = is_string($value) ? trim($value) : ($value instanceof DateTimeInterface || is_int($value) || is_float($value) || $value === null ? $value : (string) $value);
                    }

                    yield ['row' => (int) $rowNumber, 'cells' => $cells, 'formulas' => $formulas];
                }
            }
        } finally {
            $reader->close();
        }
    }

    /** The name of the sheet read (after rows() has started). */
    public function sheetName(): ?string
    {
        return $this->sheetName;
    }
}
