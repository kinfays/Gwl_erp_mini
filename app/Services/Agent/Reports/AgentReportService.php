<?php

namespace App\Services\Agent\Reports;

use App\Models\AgentFile;
use App\Models\AgentRun;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Agent\AgentAccess;
use App\Services\Agent\AgentModuleRegistry;
use App\Services\Agent\Contracts\AgentModule;
use App\Services\Agent\Contracts\DocumentSlot;
use App\Services\Agent\Contracts\ReportRenderer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The ONLY writer of agent_files and of report files (docs/24-agent-platform.md, Reports).
 *  1. preview(): called by the prepare_report tool inside a run. The spec is checked (ReportSpec), every slot is resolved FOR
 *     THE PERSON (to learn its row count and to warn about numbers in the text, NarrativeNumberCheck), and a `preview` row
 *     keeps the checked spec (encrypted) plus the outline. What the model gets back is the outline and counts only, never a
 *     slot's content.
 *  2. generate(): the owner presses "Create file" (in the request, so the audit row names them). AgentAccess is asked, the spec
 *     is checked again and every slot resolved again with the person's permissions as they are NOW, the model's text has been
 *     through SafeText, the renderer of the format draws it, and the file goes on the private disk under a random name. One
 *     audit row: module, format, slot names and row counts (never a title, a text, a figure or a name).
 *  3. download(): owner only, through a signed link that ends when the file expires, once (the file is deleted when read),
 *     and only while AgentAccess still allows the module.
 *  4. prune(): agent:prune removes files after gwl.agent_file_ttl_minutes, and any file in the folder that no row owns.
 */
class AgentReportService
{
    /** @var array<string, class-string<ReportRenderer>> */
    public const RENDERERS = [
        'pdf' => PdfReportRenderer::class,
        'docx' => DocxReportRenderer::class,
        'pptx' => PptxReportRenderer::class,
    ];

    public function __construct(
        protected AgentAccess $access,
        protected AgentModuleRegistry $modules,
        protected ReportSpec $specs,
        protected NarrativeNumberCheck $numbers,
    ) {}

    /** @return list<string> */
    public function formats(): array
    {
        return array_keys(self::RENDERERS);
    }

    public function enabled(AgentModule $module): bool
    {
        return (bool) config('gwl.agent_reports_enabled', true) && $module->documentSlots() !== [];
    }

    /** @return array<string, DocumentSlot> the slots of the module this person may use, by name */
    public function slotsFor(AgentModule $module, User $user): array
    {
        $slots = [];

        foreach ($module->documentSlots() as $slot) {
            if ($slot->availableTo($user)) {
                $slots[$slot->name()] = $slot;
            }
        }

        return $slots;
    }

    public static function ttlMinutes(): int
    {
        return max(1, (int) config('gwl.agent_file_ttl_minutes', 60));
    }

    // ------------------------------------------------------------------ 1. preview (inside a run)

    /** @return array<string, mixed> the tool result (outline and counts only) */
    public function preview(User $user, AgentModule $module, AgentRun $run, array $input): array
    {
        $checked = $this->specs->check($input, $this->slotsFor($module, $user), $this->formats(), $user);

        if (! $checked['ok']) {
            return ['status' => 'invalid_spec', 'problems' => $checked['problems']];
        }

        $spec = $checked['spec'];
        $resolved = $this->resolve($user, $module, $spec);

        if ($resolved['problems'] !== []) {
            return ['status' => 'invalid_spec', 'problems' => $resolved['problems']];
        }

        $outline = [];

        foreach ($spec['sections'] as $i => $section) {
            $outline[] = [
                'heading' => $section['heading'],
                'blocks' => array_map(fn (array $block, int $j) => isset($block['text'])
                    ? ['kind' => 'text', 'words' => str_word_count($block['text'])]
                    : ['kind' => 'slot', 'slot' => $block['slot'], 'title' => $resolved['blocks'][$i][$j]['title'], 'rows' => $resolved['blocks'][$i][$j]['row_count']],
                    $section['blocks'], array_keys($section['blocks'])),
            ];
        }

        $warnings = $this->numbers->warnings($this->texts($spec), array_merge(...array_map('array_values', $resolved['blocks'] ?: [[]])));
        $preview = ['title' => $spec['title'], 'format' => $spec['format'], 'outline' => $outline, 'warnings' => $warnings];

        AgentFile::query()->create([
            'user_id' => $user->id,
            'conversation_id' => $run->conversation_id,
            'run_id' => $run->id,
            'module' => $module->slug(),
            'format' => $spec['format'],
            'status' => AgentFile::PREVIEW,
            'token' => Str::random(48),
            'spec' => $spec,
            'preview' => $preview,
            'expires_at' => now()->addMinutes(self::ttlMinutes()),
        ]);

        return [
            'status' => 'preview_ready',
            'format' => $spec['format'],
            'title' => $spec['title'],
            'outline' => $outline,
            'warnings' => $warnings,
            'next_step' => 'The person sees this outline under your answer and presses "Create file" to make the file. Tell them so in one line. If there are warnings, correct the text and call prepare_report again.',
        ];
    }

    // ------------------------------------------------------------------ 2. generate (the owner, in a request)

    public function generate(User $user, int $fileId): AgentFile
    {
        $file = $this->owned($user, $fileId);
        $module = $this->modules->find($file->module);
        abort_unless($module && $this->access->allows($user, $file->module), 403);

        return DB::transaction(function () use ($user, $file, $module): AgentFile {
            /** @var AgentFile $locked */
            $locked = AgentFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== AgentFile::PREVIEW || $locked->isExpired()) {
                throw ValidationException::withMessages(['file' => 'This preview has expired or was already used. Ask the assistant to prepare it again.']);
            }

            $checked = $this->specs->check($locked->spec, $this->slotsFor($module, $user), $this->formats(), $user);
            $document = $checked['ok'] ? $this->document($user, $module, $checked['spec']) : null;

            if ($document === null) {
                throw ValidationException::withMessages(['file' => 'A part of this report is no longer available to you. Ask the assistant to prepare it again.']);
            }

            $renderer = app(self::RENDERERS[$checked['spec']['format']]);
            $bytes = $renderer->render($document);
            $path = AgentFile::FOLDER.'/'.Str::random(40).'.'.$renderer->extension();
            Storage::disk(AgentFile::DISK)->put($path, $bytes);

            $locked->forceFill([
                'status' => AgentFile::READY,
                'path' => $path,
                'size' => strlen($bytes),
                'generated_at' => now(),
                'expires_at' => now()->addMinutes(self::ttlMinutes()),
            ])->save();

            AuditLog::record('agent_file_prepared', 'agent', 'agent_file', $locked->id, null, null, [
                'module' => $locked->module,
                'format' => $locked->format,
                'slots' => $document['slot_names'],
                'rows' => $document['row_counts'],
                'customer_rows' => $document['personal'],
            ]);

            return $locked;
        });
    }

    /**
     * The document a renderer draws: the checked spec with every slot resolved for the person NOW. Null when a slot is no
     * longer theirs to read.
     */
    public function document(User $user, AgentModule $module, array $spec): ?array
    {
        $resolved = $this->resolve($user, $module, $spec);

        if ($resolved['problems'] !== []) {
            return null;
        }

        $sections = [];
        $names = [];
        $counts = [];
        $personal = false;

        foreach ($spec['sections'] as $i => $section) {
            $blocks = [];

            foreach ($section['blocks'] as $j => $block) {
                if (isset($block['text'])) {
                    $blocks[] = ['type' => 'text', 'text' => $block['text']];

                    continue;
                }

                $slot = $resolved['blocks'][$i][$j];
                $names[] = $block['slot'];
                $counts[] = $slot['row_count'];
                $personal = $personal || $slot['personal'];
                $blocks[] = ['type' => 'slot'] + $slot;
            }

            $sections[] = ['heading' => $section['heading'], 'blocks' => $blocks];
        }

        return [
            'title' => $spec['title'],
            'module' => $module->label(),
            'prepared_for' => (string) ($user->full_name ?? ''),
            'generated_at' => now()->format('j F Y, H:i'),
            'sections' => $sections,
            'personal' => $personal,
            'slot_names' => $names,
            'row_counts' => $counts,
            'footer' => 'Prepared with the '.$module->label().' assistant. Every figure, table and chart was filled in by the ERP from its own reports; the headings and text were written by the assistant.',
            'personal_note' => 'This file holds customer details. Keep it within GWL and delete it when you no longer need it.',
        ];
    }

    public function downloadUrl(AgentFile $file): ?string
    {
        if (! $file->isDownloadable()) {
            return null;
        }

        return URL::temporarySignedRoute('agent.files.download', $file->expires_at, ['file' => $file->id, 'token' => $file->token]);
    }

    // ------------------------------------------------------------------ 3. download (owner, once)

    /** @return array{bytes: string, name: string, mime: string} */
    public function download(User $user, int $fileId, string $token): array
    {
        $file = $this->owned($user, $fileId);
        abort_unless(hash_equals($file->token, $token), 404);
        abort_unless($this->access->allows($user, $file->module), 403);
        abort_unless($file->isDownloadable(), 410);

        $taken = AgentFile::query()->whereKey($file->id)->where('status', AgentFile::READY)->whereNull('consumed_at')
            ->update(['status' => AgentFile::DOWNLOADED, 'consumed_at' => now()]);
        abort_unless($taken === 1, 410);

        $disk = Storage::disk(AgentFile::DISK);
        $bytes = $disk->exists($file->path) ? (string) $disk->get($file->path) : null;
        $disk->delete($file->path);
        AgentFile::query()->whereKey($file->id)->update(['path' => null]);
        abort_if($bytes === null, 410);

        $renderer = app(self::RENDERERS[$file->format] ?? PdfReportRenderer::class);
        $name = (Str::slug((string) ($file->preview['title'] ?? '')) ?: 'report').'.'.$renderer->extension();

        return ['bytes' => $bytes, 'name' => $name, 'mime' => $renderer->mime()];
    }

    // ------------------------------------------------------------------ 4. clean up

    /** Deletes the files on disk of these rows, then the rows (a conversation deleted by its owner or by agent:prune). */
    public function forget(Builder $files): int
    {
        $count = 0;

        foreach ((clone $files)->whereNotNull('path')->pluck('path') as $path) {
            Storage::disk(AgentFile::DISK)->delete($path);
        }

        $files->chunkById(200, function ($chunk) use (&$count) {
            $count += AgentFile::query()->whereIn('id', $chunk->modelKeys())->delete();
        });

        return $count;
    }

    /** @return array{expired: int, orphans: int} */
    public function prune(): array
    {
        $disk = Storage::disk(AgentFile::DISK);
        $expired = 0;

        AgentFile::query()->whereIn('status', [AgentFile::PREVIEW, AgentFile::READY])->where('expires_at', '<', now())
            ->chunkById(200, function ($files) use ($disk, &$expired) {
                foreach ($files as $file) {
                    if ($file->path) {
                        $disk->delete($file->path);
                    }

                    $file->forceFill(['status' => AgentFile::EXPIRED, 'path' => null])->save();
                    $expired++;
                }
            });

        // A file in the folder that no ready row owns (a crash between writing and saving): removed once it is older than the TTL.
        $owned = array_flip(AgentFile::query()->whereNotNull('path')->pluck('path')->all());
        $orphans = 0;

        foreach ($disk->files(AgentFile::FOLDER) as $path) {
            if (! isset($owned[$path]) && $disk->lastModified($path) < now()->subMinutes(self::ttlMinutes())->getTimestamp()) {
                $disk->delete($path);
                $orphans++;
            }
        }

        return ['expired' => $expired, 'orphans' => $orphans];
    }

    // ------------------------------------------------------------------ helpers

    protected function owned(User $user, int $fileId): AgentFile
    {
        $file = AgentFile::query()->whereKey($fileId)->where('user_id', $user->id)->first();
        abort_unless($file, 404);

        return $file;
    }

    /**
     * Resolves every slot of a checked spec for the person. A slot outside their reach or permission is a problem (the same
     * words for both), never a widening.
     *
     * @return array{blocks: array<int, array<int, array>>, problems: list<string>}
     */
    protected function resolve(User $user, AgentModule $module, array $spec): array
    {
        $slots = $this->slotsFor($module, $user);
        $blocks = [];
        $problems = [];

        foreach ($spec['sections'] as $i => $section) {
            foreach ($section['blocks'] as $j => $block) {
                if (! isset($block['slot'])) {
                    continue;
                }

                $slot = $slots[$block['slot']] ?? null;

                try {
                    abort_unless($slot, 404);
                    $blocks[$i][$j] = $this->normalise($slot->resolve($user, $block['arguments'] ?? []));
                } catch (HttpExceptionInterface|ModelNotFoundException) {
                    $problems[] = 'sections.'.$i.'.blocks.'.$j.': not available to this person';
                }
            }
        }

        return ['blocks' => $blocks, 'problems' => $problems];
    }

    /** Every block has every key, so the renderers never guess. */
    protected function normalise(array $block): array
    {
        return [
            'title' => (string) ($block['title'] ?? ''),
            'kind' => in_array($block['kind'] ?? null, ['cards', 'table', 'chart'], true) ? $block['kind'] : 'table',
            'cards' => array_values($block['cards'] ?? []),
            'columns' => array_values($block['columns'] ?? []),
            'rows' => array_values(array_map('array_values', $block['rows'] ?? [])),
            'chart' => $block['chart'] ?? null,
            'notes' => array_values(array_filter($block['notes'] ?? [], fn ($note) => $note !== null && $note !== '')),
            'personal' => (bool) ($block['personal'] ?? false),
            'row_count' => (int) ($block['row_count'] ?? count($block['rows'] ?? $block['cards'] ?? [])),
        ];
    }

    /** @return list<string> */
    protected function texts(array $spec): array
    {
        $texts = [$spec['title']];

        foreach ($spec['sections'] as $section) {
            $texts[] = $section['heading'];

            foreach ($section['blocks'] as $block) {
                if (isset($block['text'])) {
                    $texts[] = $block['text'];
                }
            }
        }

        return $texts;
    }
}
