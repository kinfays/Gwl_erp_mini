<?php

namespace App\Services\Agent\Contracts;

use App\Models\User;

/**
 * One part of a report file that the SERVER fills in (docs/24-agent-platform.md, Reports): key figures, a table or a chart.
 * The model only names the slot and its arguments in prepare_report; it never sees what a slot holds (it is told the row
 * counts only). A slot calls the module's own services, so the person's reach applies (out of reach = 404/403), and works out
 * no figure of its own.
 *
 * resolve() returns one block:
 *  - `title` (string), `kind` (`cards` | `table` | `chart`), `notes` (list of strings), `personal` (bool: holds customer data);
 *  - `cards`: list of {label, value, detail};
 *  - `columns` + `rows` (list of lists of strings or null): every chart repeats its figures as a table;
 *  - `chart`: null, or {type: line, labels, series: [{label, values (float|null), color}]}
 *    or {type: bars, rows: [{label, value (float|null), text}], max, reference (float|null), color};
 *  - `row_count` (int).
 */
interface DocumentSlot
{
    /** e.g. `kpi.cards`, `table.forecast`. */
    public function name(): string;

    /** What the slot shows and when to use it (sent to the model). */
    public function description(): string;

    /** @return array<string, mixed> JSON schema properties of the slot's arguments (sent to the model). */
    public function argumentSchema(): array;

    /** @return array<string, mixed> Laravel rules of the arguments; any argument not named here is refused. */
    public function rules(): array;

    /** Whether this person may use the slot at all (a permission the slot needs). */
    public function availableTo(User $user): bool;

    /** @return array<string, mixed> the block described above. */
    public function resolve(User $user, array $arguments): array;
}
