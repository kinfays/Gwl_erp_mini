<?php

namespace App\Services\Agent\Reports;

use App\Services\Agent\Contracts\ReportRenderer;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;

/**
 * A report as a Word file (PHPWord). Every value goes in as text with output escaping on, so nothing in a value can become
 * markup; charts are PNGs (ReportChartPng) with their figures as a table under them.
 */
class DocxReportRenderer implements ReportRenderer
{
    public function format(): string
    {
        return 'docx';
    }

    public function extension(): string
    {
        return 'docx';
    }

    public function mime(): string
    {
        return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    }

    public function render(array $document): string
    {
        Settings::setOutputEscapingEnabled(true);

        $word = new PhpWord;
        $word->setDefaultFontName('Calibri');
        $word->setDefaultFontSize(10);
        $word->addTitleStyle(1, ['size' => 18, 'bold' => true]);
        $word->addTitleStyle(2, ['size' => 14, 'bold' => true, 'color' => '1F2937']);
        $word->addTitleStyle(3, ['size' => 11, 'bold' => true]);
        $word->getDocInfo()->setTitle($document['title'])->setCreator('GWL ERP');

        $section = $word->addSection(['marginLeft' => 900, 'marginRight' => 900, 'marginTop' => 900, 'marginBottom' => 900]);
        $section->addTitle($document['title'], 1);
        $section->addText(implode('   ', array_filter([
            'Module: '.$document['module'],
            $document['prepared_for'] !== '' ? 'Prepared for: '.$document['prepared_for'] : null,
            'Generated: '.$document['generated_at'],
        ])), ['color' => '475569', 'size' => 9]);

        if ($document['personal']) {
            $section->addText($document['personal_note'], ['bold' => true, 'color' => '92400E', 'size' => 9]);
        }

        $grid = ['borderSize' => 6, 'borderColor' => 'B9C4D2', 'cellMargin' => 60];

        foreach ($document['sections'] as $part) {
            $section->addTitle($part['heading'], 2);

            foreach ($part['blocks'] as $block) {
                if ($block['type'] === 'text') {
                    foreach (preg_split("/\n{2,}/", $block['text']) as $paragraph) {
                        $run = $section->addTextRun(['spaceAfter' => 120]);

                        foreach (explode("\n", $paragraph) as $i => $line) {
                            if ($i > 0) {
                                $run->addTextBreak();
                            }

                            $run->addText($line);
                        }
                    }

                    continue;
                }

                $section->addTitle($block['title'], 3);

                if ($block['cards'] !== []) {
                    $table = $section->addTable($grid);

                    foreach (array_chunk($block['cards'], 3) as $line) {
                        $table->addRow();

                        foreach ($line as $card) {
                            $cell = $table->addCell(3300, ['bgColor' => 'F8FAFC']);
                            $cell->addText((string) ($card['label'] ?? ''), ['size' => 8, 'color' => '475569']);
                            $cell->addText((string) ($card['value'] ?? '—'), ['size' => 12, 'bold' => true]);

                            if (! empty($card['detail'])) {
                                $cell->addText((string) $card['detail'], ['size' => 8, 'color' => '475569']);
                            }
                        }
                    }
                }

                $png = ReportChartPng::png($block['chart']);

                if ($png !== null) {
                    $section->addImage($png, ['width' => 470]);
                }

                if ($block['columns'] !== []) {
                    $table = $section->addTable($grid);
                    $table->addRow();

                    foreach ($block['columns'] as $column) {
                        $table->addCell(null, ['bgColor' => 'EDF2F7'])->addText((string) $column, ['bold' => true, 'size' => 8]);
                    }

                    foreach ($block['rows'] as $row) {
                        $table->addRow();

                        foreach ($row as $cell) {
                            $table->addCell()->addText((string) ($cell ?? '—'), ['size' => 8]);
                        }
                    }

                    if ($block['rows'] === []) {
                        $table->addRow();
                        $table->addCell(null, ['gridSpan' => count($block['columns'])])->addText('Nothing to show.', ['size' => 8]);
                    }
                }

                foreach ($block['notes'] as $note) {
                    $section->addText((string) $note, ['size' => 8, 'color' => '475569']);
                }
            }
        }

        $section->addText($document['footer'], ['size' => 8, 'color' => '475569']);

        $path = tempnam(sys_get_temp_dir(), 'agentdocx');

        try {
            IOFactory::createWriter($word, 'Word2007')->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }
}
