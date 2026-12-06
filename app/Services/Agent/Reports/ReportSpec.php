<?php

namespace App\Services\Agent\Reports;

use App\Models\User;
use App\Services\Agent\Contracts\DocumentSlot;
use Illuminate\Support\Facades\Validator;

/**
 * The ONE check of a report spec written by the model (docs/24-agent-platform.md, Reports). A spec is:
 *
 *   {title, format?, sections: [{heading, blocks: [{text} | {slot, arguments?}]}]}
 *
 * Nothing else is accepted: an unknown key anywhere, an unknown slot (or one the person may not use), an argument the slot does
 * not name, an argument its rules refuse (a count over its cap included), too many sections/blocks/slots or text over the
 * caps is a problem, and a spec with any problem is refused as a whole. The model's text is cleaned by SafeText here, so what
 * is stored is already clean. Problems name the place (`sections.1.blocks.0`) and the rule, never a value.
 */
class ReportSpec
{
    public const MAX_TITLE = 120;

    public const MAX_HEADING = 120;

    public const MAX_TEXT = 2000;

    public const MAX_SECTIONS = 12;

    public const MAX_BLOCKS_PER_SECTION = 10;

    public const MAX_SLOTS = 15;

    /**
     * @param  array<string, DocumentSlot>  $slots  the slots this person may use, by name
     * @param  list<string>  $formats
     * @return array{ok: bool, problems: list<string>, spec: array|null}
     */
    public function check(mixed $input, array $slots, array $formats, User $user): array
    {
        $problems = [];

        if (! is_array($input)) {
            return ['ok' => false, 'problems' => ['the report must be an object'], 'spec' => null];
        }

        $this->onlyKeys($input, ['title', 'format', 'sections'], 'report', $problems);
        $title = SafeText::line($input['title'] ?? '', self::MAX_TITLE);
        $format = (string) ($input['format'] ?? ($formats[0] ?? 'pdf'));

        if ($title === '') {
            $problems[] = 'title: required';
        }

        if (! in_array($format, $formats, true)) {
            $problems[] = 'format: must be one of '.implode(', ', $formats);
        }

        $sections = $input['sections'] ?? null;

        if (! is_array($sections) || ! array_is_list($sections) || $sections === []) {
            $problems[] = 'sections: a list of 1 to '.self::MAX_SECTIONS.' sections is required';
            $sections = [];
        } elseif (count($sections) > self::MAX_SECTIONS) {
            $problems[] = 'sections: at most '.self::MAX_SECTIONS;
        }

        $clean = [];
        $slotCount = 0;

        foreach (array_slice($sections, 0, self::MAX_SECTIONS) as $i => $section) {
            $at = 'sections.'.$i;

            if (! is_array($section)) {
                $problems[] = $at.': must be an object';

                continue;
            }

            $this->onlyKeys($section, ['heading', 'blocks'], $at, $problems);
            $heading = SafeText::line($section['heading'] ?? '', self::MAX_HEADING);
            $blocks = $section['blocks'] ?? null;

            if ($heading === '') {
                $problems[] = $at.'.heading: required';
            }

            if (! is_array($blocks) || ! array_is_list($blocks) || $blocks === []) {
                $problems[] = $at.'.blocks: a list of 1 to '.self::MAX_BLOCKS_PER_SECTION.' blocks is required';
                $blocks = [];
            } elseif (count($blocks) > self::MAX_BLOCKS_PER_SECTION) {
                $problems[] = $at.'.blocks: at most '.self::MAX_BLOCKS_PER_SECTION;
            }

            $cleanBlocks = [];

            foreach (array_slice($blocks, 0, self::MAX_BLOCKS_PER_SECTION) as $j => $block) {
                $where = $at.'.blocks.'.$j;
                $checked = $this->block($block, $where, $slots, $user, $problems);

                if ($checked === null) {
                    continue;
                }

                if (isset($checked['slot']) && ++$slotCount > self::MAX_SLOTS) {
                    $problems[] = $where.': at most '.self::MAX_SLOTS.' slots in a report';

                    continue;
                }

                $cleanBlocks[] = $checked;
            }

            $clean[] = ['heading' => $heading, 'blocks' => $cleanBlocks];
        }

        $problems = array_values(array_unique($problems));

        return $problems === []
            ? ['ok' => true, 'problems' => [], 'spec' => ['title' => $title, 'format' => $format, 'sections' => $clean]]
            : ['ok' => false, 'problems' => array_slice($problems, 0, 20), 'spec' => null];
    }

    /** @param  array<string, DocumentSlot>  $slots */
    protected function block(mixed $block, string $where, array $slots, User $user, array &$problems): ?array
    {
        if (! is_array($block)) {
            $problems[] = $where.': must be an object';

            return null;
        }

        $hasText = array_key_exists('text', $block);
        $hasSlot = array_key_exists('slot', $block);

        if ($hasText === $hasSlot) {
            $problems[] = $where.': give either text or a slot';

            return null;
        }

        if ($hasText) {
            $this->onlyKeys($block, ['text'], $where, $problems);
            $text = SafeText::clean($block['text'], self::MAX_TEXT);

            if ($text === '') {
                $problems[] = $where.'.text: empty';

                return null;
            }

            return ['text' => $text];
        }

        $this->onlyKeys($block, ['slot', 'arguments'], $where, $problems);
        $name = is_string($block['slot']) ? $block['slot'] : '';
        $slot = $slots[$name] ?? null;

        if (! $slot || ! $slot->availableTo($user)) {
            $problems[] = $where.'.slot: unknown or not available';

            return null;
        }

        $arguments = $block['arguments'] ?? [];

        if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            $problems[] = $where.'.arguments: must be an object';

            return null;
        }

        $rules = $slot->rules();

        foreach (array_keys($arguments) as $key) {
            if (! array_key_exists($key, $rules)) {
                $problems[] = $where.'.arguments.'.$key.': not an argument of '.$name;
            }
        }

        $validator = Validator::make($arguments, $rules);

        if ($validator->fails()) {
            foreach (array_keys($validator->errors()->toArray()) as $field) {
                $problems[] = $where.'.arguments.'.$field.': not allowed';
            }

            return null;
        }

        return ['slot' => $name, 'arguments' => array_filter($validator->validated(), fn ($value) => $value !== null)];
    }

    protected function onlyKeys(array $value, array $allowed, string $where, array &$problems): void
    {
        foreach (array_keys($value) as $key) {
            if (! in_array($key, $allowed, true)) {
                $problems[] = $where.': unknown field '.preg_replace('/[^a-z0-9_]/i', '', (string) $key);
            }
        }
    }
}
