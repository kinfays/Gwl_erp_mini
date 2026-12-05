<?php

namespace App\Services\Commercial;

use App\Jobs\Commercial\RebuildCommercialFacts;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The ONLY place that maps a service category to its group, and the only reader of `com_category_groups`
 * (docs/23-module-commercial.md section 1). The module is between PRIVATE and Government (MDAs) ONLY (countedSegments()).
 * "All" is never stored: it is Private + Government, the same as the Total used by targets.
 *
 *  - The stored group `others` means "Not counted": a category mapped there, a code that is not in the table and a blank
 *    category are kept in the data (and in the file's reconciliation) but excluded from EVERY read: facts through
 *    Vocabulary::applySegment(), customer rows through applyCounted() / applyToCustomers() (CommercialScope::customers()
 *    applies it to every customer read). Never write a list of groups or codes anywhere else.
 *  - A code that is not in the table (or blank) is "Unknown" and UNMAPPED: the upload preview names it to the uploader with its
 *    customer count (never an amount), and the Overview tells the people who may edit the mapping.
 *  - A code moved from Not counted to Private or Government takes effect through `commercial:rebuild-facts` (queued here).
 *  - Only super_admin edits the mapping (save()). Every change is audited (codes and group names only), bumps the books version
 *    of every region and queues a rebuild of the facts of every live upload. Nothing is deleted, only regrouped.
 *
 * The map is read once per request (and once per queued job: call flush() first in a long-running process).
 */
class CategoryGroups
{
    public const PRIVATE = 'private';

    public const MDA = 'mda';

    public const OTHERS = 'others';

    /** The stored groups, in the company report's order. `others` is shown as "Not counted" and is never read. */
    public const GROUPS = [self::PRIVATE => 'Private', self::MDA => 'MDAs', self::OTHERS => self::NOT_COUNTED];

    public const NOT_COUNTED = 'Not counted';

    /** The groups the module counts, in order. Everything else (Not counted, unmapped, blank) is left out of every read. */
    public const COUNTED = [self::PRIVATE, self::MDA];

    public const UNKNOWN = 'Unknown';

    /** @var array<string, array{code: string, name: string, segment: string, sort_order: int, confirmed: bool}>|null */
    private static ?array $map = null;

    /** @return array<string, array{code: string, name: string, segment: string, sort_order: int, confirmed: bool}> code => row */
    public static function map(): array
    {
        return self::$map ??= DB::table('com_category_groups')
            ->orderBy('sort_order')->orderBy('code')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->code => [
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'segment' => array_key_exists((string) $row->segment, self::GROUPS) ? (string) $row->segment : self::OTHERS,
                'sort_order' => (int) $row->sort_order,
                'confirmed' => (bool) $row->confirmed,
            ]])
            ->all();
    }

    /** Forget the map read so far (after a change, and at the start of a queued job). */
    public static function flush(): void
    {
        self::$map = null;
    }

    /** "611", " 611 ", 611.0 -> "611"; anything else upper-cased and trimmed; blank -> "". */
    public static function normalise(mixed $category): string
    {
        $text = trim((string) $category);

        return preg_match('/^\d+(\.0+)?$/', $text) ? (string) (int) $text : strtoupper($text);
    }

    /** @return list<string> the groups every figure is built from: Private and Government (MDAs). */
    public static function countedSegments(): array
    {
        return self::COUNTED;
    }

    public static function isCounted(string $segment): bool
    {
        return in_array($segment, self::COUNTED, true);
    }

    /** private | mda | others ("Not counted"). A code not in the table (or blank) is Not counted. */
    public static function segmentOf(mixed $category): string
    {
        return self::map()[self::normalise($category)]['segment'] ?? self::OTHERS;
    }

    /** In the table at all (a blank or unknown code is not: it is "unmapped"). */
    public static function isMapped(mixed $category): bool
    {
        $code = self::normalise($category);

        return $code !== '' && isset(self::map()[$code]);
    }

    /** "Domestic Metered (611)"; an unmapped code "Unknown (705)"; blank "Unknown". */
    public static function label(mixed $category): string
    {
        $code = self::normalise($category);

        if ($code === '') {
            return self::UNKNOWN;
        }

        return (self::map()[$code]['name'] ?? self::UNKNOWN).' ('.$code.')';
    }

    public static function groupLabel(string $segment): string
    {
        return self::GROUPS[$segment] ?? self::GROUPS[self::OTHERS];
    }

    /** @return list<string> the codes of a group in the table */
    public static function codesOf(string $segment): array
    {
        return array_values(array_map(fn (array $row) => $row['code'], array_filter(self::map(), fn (array $row) => $row['segment'] === $segment)));
    }

    /**
     * The categories of a group, for the "What is in Private?" note (name and code, in the report's order).
     *
     * @return list<array{code: string, name: string, confirmed: bool}>
     */
    public static function categoriesOf(string $segment): array
    {
        return array_values(array_map(
            fn (array $row) => ['code' => $row['code'], 'name' => $row['name'], 'confirmed' => $row['confirmed']],
            array_filter(self::map(), fn (array $row) => $row['segment'] === $segment),
        ));
    }

    /**
     * Narrows a query on customer rows to a group, by a sub-query on com_category_groups (never a copied list): Private and
     * MDAs are the codes of the table in that group; anything else ("all") is the counted groups together. A Not counted,
     * unmapped or blank category never comes back.
     */
    public static function applyToCustomers(EloquentBuilder|QueryBuilder $query, string $segment, string $column = 'com_customer_months.service_category'): EloquentBuilder|QueryBuilder
    {
        return self::isCounted($segment)
            ? $query->whereIn($column, DB::table('com_category_groups')->where('segment', $segment)->select('code'))
            : self::applyCounted($query, $column);
    }

    /** Keeps only customer rows of a counted category (Private or Government): the one filter every customer read goes through. */
    public static function applyCounted(EloquentBuilder|QueryBuilder $query, string $column = 'com_customer_months.service_category'): EloquentBuilder|QueryBuilder
    {
        return $query->whereIn($column, DB::table('com_category_groups')->whereIn('segment', self::COUNTED)->select('code'));
    }

    /**
     * Codes found in the category facts of the given uploads that are NOT in the table (blank included), with their customers.
     *
     * @param  list<int>  $uploadIds
     * @param  list<int>|null  $districtIds  null = every district of the uploads
     * @return list<array{code: string, label: string, accounts: int}>
     */
    public static function unmappedIn(array $uploadIds, ?array $districtIds = null): array
    {
        if ($uploadIds === []) {
            return [];
        }

        $query = DB::table('com_category_facts')
            ->whereIn('upload_id', $uploadIds)
            ->whereNotIn('service_category', DB::table('com_category_groups')->select('code'));

        if ($districtIds !== null) {
            $query->whereIn('district_id', $districtIds === [] ? [0] : $districtIds);
        }

        return $query->groupBy('service_category')
            ->selectRaw('service_category, SUM(accounts) as accounts')
            ->orderBy('service_category')
            ->get()
            ->map(fn ($row) => ['code' => (string) $row->service_category, 'label' => self::label((string) $row->service_category), 'accounts' => (int) $row->accounts])
            ->all();
    }

    // ------------------------------------------------------------------ editing (super_admin only)

    public static function mayEdit(?User $user): bool
    {
        return $user !== null && $user->hasRoles('super_admin');
    }

    /**
     * Saves the mapping screen. `$rows` is code => {name, segment, confirmed}; a code not yet in the table is added (it must be
     * 1 to 10 letters or digits). Nothing is ever deleted. One audit row per changed code (the code, the group before and after
     * and the NAMES of the fields that changed). After the commit: the books version of every region is bumped and the facts of
     * every live upload are rebuilt (queued). Returns the codes that changed.
     *
     * @param  array<string, array{name?: string, segment?: string, confirmed?: bool}>  $rows
     * @return list<string>
     */
    public static function save(User $actor, array $rows): array
    {
        abort_unless(self::mayEdit($actor), 403, 'Only the system administrator changes the category groups.');

        $clean = [];
        $errors = [];

        foreach ($rows as $code => $row) {
            $code = self::normalise($code);
            $name = trim((string) ($row['name'] ?? ''));
            $segment = (string) ($row['segment'] ?? '');

            if (! preg_match('/^[A-Z0-9]{1,10}$/', $code)) {
                $errors['rows'] = 'A category code is 1 to 10 letters or digits.';

                continue;
            }

            if ($name === '' || mb_strlen($name) > 120) {
                $errors['rows.'.$code.'.name'] = 'Give category '.$code.' a name (at most 120 characters).';
            }

            if (! array_key_exists($segment, self::GROUPS)) {
                $errors['rows.'.$code.'.segment'] = 'Choose Private, MDAs or Not counted for category '.$code.'.';
            }

            $clean[$code] = ['name' => $name, 'segment' => $segment, 'confirmed' => (bool) ($row['confirmed'] ?? false)];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $changed = DB::transaction(function () use ($clean): array {
            $current = DB::table('com_category_groups')->lockForUpdate()->get()->keyBy('code');
            $maxSort = (int) $current->max('sort_order');
            $changed = [];

            foreach ($clean as $code => $row) {
                $before = $current->get($code);

                if ($before === null) {
                    $maxSort += 10;
                    DB::table('com_category_groups')->insert($row + ['code' => $code, 'sort_order' => $maxSort, 'created_at' => now(), 'updated_at' => now()]);
                    $fields = ['code', 'name', 'segment', 'confirmed'];
                } else {
                    $fields = array_keys(array_filter([
                        'name' => (string) $before->name !== $row['name'],
                        'segment' => (string) $before->segment !== $row['segment'],
                        'confirmed' => (bool) $before->confirmed !== $row['confirmed'],
                    ]));

                    if ($fields === []) {
                        continue;
                    }

                    DB::table('com_category_groups')->where('code', $code)->update($row + ['updated_at' => now()]);
                }

                AuditLog::record('commercial.category_group', Permission::MODULE_COMMERCIAL, null, null, null, null, [
                    'code' => $code,
                    'group_before' => $before ? self::groupLabel((string) $before->segment) : null,
                    'group_after' => self::groupLabel($row['segment']),
                    'fields' => $fields,
                ]);

                $changed[] = ['code' => $code, 'regroups' => $before === null || in_array('segment', $fields, true)];
            }

            return $changed;
        });

        self::flush();

        if ($changed !== []) {
            foreach (DB::table('regions')->pluck('id') as $regionId) {
                CommercialBooksVersion::touch((int) $regionId);
            }

            // The facts hold each customer's group, so a regrouping is followed by a rebuild of every live upload.
            if (collect($changed)->contains('regroups', true)) {
                RebuildCommercialFacts::dispatch()->afterCommit();
            }
        }

        return array_column($changed, 'code');
    }
}
