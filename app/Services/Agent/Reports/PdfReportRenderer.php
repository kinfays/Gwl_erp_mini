<?php

namespace App\Services\Agent\Reports;

use App\Services\Agent\Contracts\ReportRenderer;
use Dompdf\Dompdf;
use Dompdf\Options;

/** A report as an A4 PDF (Dompdf, no remote resources; charts are inline SVG). */
class PdfReportRenderer implements ReportRenderer
{
    public function format(): string
    {
        return 'pdf';
    }

    public function extension(): string
    {
        return 'pdf';
    }

    public function mime(): string
    {
        return 'application/pdf';
    }

    /** The HTML handed to Dompdf (Blade escapes every value). */
    public function html(array $document): string
    {
        return view('agent.reports.pdf', ['document' => $document, 'chart' => ReportChart::svg(...)])->render();
    }

    public function render(array $document): string
    {
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $pdf = new Dompdf($options);
        $pdf->loadHtml($this->html($document));
        $pdf->setPaper('a4', 'portrait');
        $pdf->render();

        return (string) $pdf->output();
    }
}
