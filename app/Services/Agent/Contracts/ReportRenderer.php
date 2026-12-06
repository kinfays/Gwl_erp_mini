<?php

namespace App\Services\Agent\Contracts;

/**
 * Turns a report document (AgentReportService::document()) into the bytes of one file format. Renders only what the document
 * holds: every value in it is already a string written by the module, and every piece of the model's text has been through
 * SafeText.
 */
interface ReportRenderer
{
    /** `pdf`, `docx` or `pptx`. */
    public function format(): string;

    public function extension(): string;

    public function mime(): string;

    public function render(array $document): string;
}
