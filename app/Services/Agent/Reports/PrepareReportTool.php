<?php

namespace App\Services\Agent\Reports;

use App\Models\AgentRun;
use App\Models\User;
use App\Services\Agent\Contracts\AgentModule;
use App\Services\Agent\Contracts\AgentTool;

/**
 * The platform's report tool (docs/24-agent-platform.md, Reports), added by the orchestrator to a module that offers document
 * slots. The model writes the title, headings and short text and NAMES slots; the server fills the slots in. The result is an
 * outline with row counts and number warnings (AgentReportService::preview()); it never carries a slot's content. Nothing is
 * made until the person presses "Create file" on the screen.
 */
class PrepareReportTool implements AgentTool
{
    public function __construct(
        protected AgentModule $module,
        protected AgentRun $run,
        protected User $user,
        protected AgentReportService $reports,
    ) {}

    public function name(): string
    {
        return 'prepare_report';
    }

    public function description(): string
    {
        $lines = [];

        foreach ($this->reports->slotsFor($this->module, $this->user) as $slot) {
            $arguments = implode(', ', array_keys($slot->argumentSchema())) ?: 'none';
            $lines[] = '- '.$slot->name().': '.$slot->description().' Arguments: '.$arguments.'.';
        }

        return 'Prepares a report FILE for the person to review and download, only when they ask for a report, a document or a file. '
            .'You write the title, the section headings and short paragraphs; key figures, tables and charts are SLOTS that the server fills in from the ERP. '
            .'Never type a figure into a paragraph unless the same figure is in one of the report\'s slots (the server warns about any other number). '
            .'You do not see what a slot holds, only how many rows it has. A block is either {"text": "..."} or {"slot": "name", "arguments": {...}}. '
            ."Slots you may use:\n".implode("\n", $lines);
    }

    public function inputSchema(): array
    {
        $slots = array_keys($this->reports->slotsFor($this->module, $this->user));

        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'maxLength' => ReportSpec::MAX_TITLE],
                'format' => ['type' => 'string', 'enum' => $this->reports->formats(), 'description' => 'File format; pdf when the person does not say.'],
                'sections' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => ReportSpec::MAX_SECTIONS,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'heading' => ['type' => 'string', 'maxLength' => ReportSpec::MAX_HEADING],
                            'blocks' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => ReportSpec::MAX_BLOCKS_PER_SECTION,
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'text' => ['type' => 'string', 'maxLength' => ReportSpec::MAX_TEXT],
                                        'slot' => ['type' => 'string', 'enum' => $slots],
                                        'arguments' => ['type' => 'object'],
                                    ],
                                    'additionalProperties' => false,
                                ],
                            ],
                        ],
                        'required' => ['heading', 'blocks'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['title', 'sections'],
            'additionalProperties' => false,
        ];
    }

    public function rules(): array
    {
        // The shape is checked in full by ReportSpec; these only make sure the keys arrive.
        return ['title' => ['required', 'string'], 'format' => ['nullable', 'string'], 'sections' => ['required', 'array']];
    }

    public function allowedFields(): array
    {
        return [
            'status' => true,
            'format' => true,
            'title' => true,
            'outline' => ['*' => ['heading' => true, 'blocks' => ['*' => array_fill_keys(['kind', 'words', 'slot', 'title', 'rows'], true)]]],
            'warnings' => ['*' => true],
            'problems' => ['*' => true],
            'next_step' => true,
        ];
    }

    public function run(User $user, array $arguments): array
    {
        return $this->reports->preview($user, $this->module, $this->run, $arguments);
    }
}
