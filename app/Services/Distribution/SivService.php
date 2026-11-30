<?php

namespace App\Services\Distribution;

use App\Models\AuditLog;
use App\Models\District;
use App\Models\DistSivReading;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supply Input Volumes (docs/22-module-distribution.md): the ONE place for every rule and every write of `dist_siv_readings`.
 * SIV is recorded per DISTRICT and every rule runs per (district, month); two districts have independent chains.
 *
 *  - volume_supplied = final - initial is worked out ONLY by supplied() (bcmath, scale 3). No SQL twin; never in Blade, an
 *    export or a count; the screens show the stored value and the live preview calls supplied() too.
 *  - Final must be >= Initial.
 *  - A district's months form one chain on one continuous meter: Initial is that district's previous Final and cannot be
 *    typed, except for the district's very first reading.
 *  - A new month must be the month right after the district's latest live one (no gaps, no duplicates) and must not be after
 *    the current month (the current month itself may be entered, so the reading can be taken at month end).
 *  - Only the district's LATEST live month may be edited or voided. A void needs a reason, keeps the row and frees the month.
 *    Nothing is hard-deleted.
 *  - Every write: permission, then in one transaction the district and the reading are re-read lockForUpdate inside the
 *    actor's DistributionScope reach and authorised on that copy, then the rule, then one AuditLog row (ids, district id, the
 *    period and field names only: never a volume or a reason). Edits carry the lock_version they opened (SivConflictException).
 *    region_id on the reading is copied from the district. After the commit DistributionBooksVersion of the region is bumped,
 *    so NRW (read through SupplyReader) sees the change.
 */
class SivService
{
    public const MODULE = Permission::MODULE_DISTRIBUTION;

    /** monthTable() row states. */
    public const ENTERED = 'entered';

    public const OPEN = 'open';

    public const OPEN_FIRST = 'open_first';

    public const BLOCKED = 'blocked';

    public const BEFORE_START = 'before_start';

    public const FUTURE = 'future';

    public function __construct(protected DistributionScope $scope) {}

    // ------------------------------------------------------------------ the calculation (the only one)

    /** Volume supplied in the month: final - initial, both normalised m3 strings, at scale 3. */
    public function supplied(string $initial, string $final): string
    {
        return bcsub(Volume::normalise($final), Volume::normalise($initial), Volume::SCALE);
    }

    /**
     * What the screen shows while the officer types: the supplied volume, or why there is none yet. Same calculation as a save.
     *
     * @return array{supplied: string|null, error: string|null}
     */
    public function preview(mixed $initialInput, mixed $finalInput): array
    {
        $initial = Volume::parse($initialInput);
        $final = Volume::parse($finalInput);

        if ($initial === null || $final === null) {
            return ['supplied' => null, 'error' => null];
        }

        if (Volume::compare($final, $initial) < 0) {
            return ['supplied' => null, 'error' => 'The final volume is less than the initial volume.'];
        }

        return ['supplied' => $this->supplied($initial, $final), 'error' => null];
    }

    // ------------------------------------------------------------------ reading the chain

    public function latest(District $district): ?DistSivReading
    {
        return $this->liveOf($district)->orderByDesc('period_month')->first();
    }

    /** The month the district must enter next, or null when it has no reading yet (any first month). */
    public function nextMonth(District $district): ?Carbon
    {
        return $this->after($this->latest($district));
    }

    /** Initial of the district's next month: its latest Final, or null for a first reading (typed). */
    public function prefillInitial(District $district): ?string
    {
        return $this->latest($district)?->final_volume;
    }

    /** Whether this is the first live month of its district (the only one whose Initial is typed). */
    public function isFirst(DistSivReading $reading): bool
    {
        return ! DistSivReading::query()->live()
            ->where('district_id', $reading->district_id)
            ->where('period_month', '<', $reading->period_month->toDateString())
            ->exists();
    }

    public function isFuture(Carbon $month): bool
    {
        return $month->copy()->startOfMonth()->greaterThan(today()->startOfMonth());
    }

    /**
     * One month for a set of districts (the month view): each district's reading for the month, or why it has none, and the
     * total of the stored volume_supplied values of the districts that have one (bcmath; null when none has, never zero).
     * Three queries whatever the number of districts.
     *
     * @param  Collection<int, District>  $districts
     * @return array{rows: list<array{district: District, reading: DistSivReading|null, state: string, message: string|null, prefill: string|null, next: Carbon|null}>, total: string|null, entered: int, count: int, month: Carbon}
     */
    public function monthTable(Collection $districts, Carbon $month): array
    {
        $month = $month->copy()->startOfMonth()->startOfDay();
        $ids = $districts->pluck('id')->all();

        $readings = $ids === [] ? collect() : DistSivReading::query()->live()
            ->whereIn('district_id', $ids)
            ->whereDate('period_month', $month->toDateString())
            ->get()
            ->keyBy('district_id');

        $latest = $ids === [] ? collect() : DistSivReading::query()->live()
            ->whereIn('district_id', $ids)
            ->whereRaw('period_month = (SELECT MAX(r2.period_month) FROM dist_siv_readings r2 WHERE r2.district_id = dist_siv_readings.district_id AND r2.voided_at IS NULL)')
            ->get()
            ->keyBy('district_id');

        $first = $ids === [] ? collect() : DistSivReading::query()->live()
            ->whereIn('district_id', $ids)
            ->groupBy('district_id')
            ->selectRaw('district_id, MIN(period_month) AS first_month')
            ->pluck('first_month', 'district_id');

        $total = '0.000';
        $entered = 0;
        $rows = [];

        foreach ($districts as $district) {
            $reading = $readings->get($district->id);
            $last = $latest->get($district->id);
            $next = $this->after($last);
            [$state, $message] = match (true) {
                $reading !== null => [self::ENTERED, null],
                $this->isFuture($month) => [self::FUTURE, $month->format('F Y').' has not started yet.'],
                $last === null => [self::OPEN_FIRST, null],
                $next->equalTo($month) => [self::OPEN, null],
                $month->greaterThan($next) => [self::BLOCKED, 'Enter '.$next->format('F Y').' first.'],
                default => [self::BEFORE_START, 'Records for this district start in '.Carbon::parse($first->get($district->id))->format('F Y').'.'],
            };

            if ($reading) {
                $entered++;
                $total = bcadd($total, Volume::normalise($reading->volume_supplied), Volume::SCALE);
            }

            $rows[] = [
                'district' => $district,
                'reading' => $reading,
                'state' => $state,
                'message' => $message,
                'prefill' => $state === self::OPEN ? $last->final_volume : null,
                'next' => $next,
            ];
        }

        return ['rows' => $rows, 'total' => $entered > 0 ? $total : null, 'entered' => $entered, 'count' => count($rows), 'month' => $month];
    }

    /**
     * The twelve months of a year for one district, laid out like the officer's sheet, with the year total of the stored
     * volume_supplied values (bcmath; null when no month of the year is recorded, never zero).
     *
     * @return array{rows: list<array{month: Carbon, reading: DistSivReading|null, is_next: bool, is_latest: bool}>, total: string|null, recorded: int, next: Carbon|null, latest: DistSivReading|null}
     */
    public function yearTable(District $district, int $year): array
    {
        $readings = $this->liveOf($district)
            ->whereBetween('period_month', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31 23:59:59', $year)])
            ->orderBy('period_month')
            ->get()
            ->keyBy(fn (DistSivReading $reading) => $reading->period_month->format('Y-m'));

        $latest = $this->latest($district);
        $next = $this->after($latest);
        $total = '0.000';
        $rows = [];

        for ($m = 1; $m <= 12; $m++) {
            $month = Carbon::create($year, $m, 1)->startOfDay();
            $reading = $readings->get($month->format('Y-m'));

            if ($reading) {
                $total = bcadd($total, Volume::normalise($reading->volume_supplied), Volume::SCALE);
            }

            $rows[] = [
                'month' => $month,
                'reading' => $reading,
                'is_next' => $next !== null && $next->equalTo($month) && ! $this->isFuture($month),
                'is_latest' => $reading !== null && $latest !== null && $latest->is($reading),
            ];
        }

        return ['rows' => $rows, 'total' => $readings->isEmpty() ? null : $total, 'recorded' => $readings->count(), 'next' => $next, 'latest' => $latest];
    }

    /** @return list<int> the years a picker offers, newest first: from the earliest reading's year (or this year) to this year. */
    public function years(?District $district = null): array
    {
        $query = DistSivReading::query()->live();
        $first = ($district ? $query->where('district_id', $district->id) : $query)->min('period_month');
        $to = today()->year;
        $from = $first ? min(Carbon::parse($first)->year, $to) : $to;

        return range($to, $from);
    }

    // ------------------------------------------------------------------ writes

    /**
     * Records the next month of a district.
     *
     * @param  array{period_month?: mixed, initial_volume?: mixed, final_volume?: mixed}  $data  initial_volume is read only for
     *                                                                                           the district's first reading
     */
    public function record(User $actor, int|string $districtId, array $data): DistSivReading
    {
        $this->guard($actor);

        // Out of reach is a 404 before anything typed is looked at, so a validation message never hints at another district.
        $this->scope->findDistrict($actor, $districtId);

        $month = $this->month($data['period_month'] ?? null);
        $final = $this->volume($data['final_volume'] ?? null, 'final_volume', 'final');

        try {
            return $this->bumped(DB::transaction(function () use ($actor, $districtId, $data, $month, $final): DistSivReading {
                $district = $this->lockDistrict($actor, $districtId);

                if ($this->isFuture($month)) {
                    throw ValidationException::withMessages(['period_month' => $month->format('F Y').' has not started yet, so it cannot be entered.']);
                }

                $latest = $this->liveOf($district)->orderByDesc('period_month')->lockForUpdate()->first();

                if ($latest) {
                    $expected = $this->after($latest);

                    if (! $month->equalTo($expected)) {
                        $message = match (true) {
                            $month->greaterThan($expected) => 'Enter '.$expected->format('F Y').' first.',
                            $this->liveOf($district)->whereDate('period_month', $month->toDateString())->exists() => $month->format('F Y').' is already recorded for this district. Only its latest month ('.$latest->period_month->format('F Y').') can be changed.',
                            default => 'The months of this district start later than '.$month->format('F Y').'. The next month to enter is '.$expected->format('F Y').'.',
                        };

                        throw ValidationException::withMessages(['period_month' => $message]);
                    }

                    // One continuous meter: the month starts where the district's last one ended. A typed value is ignored.
                    $initial = Volume::normalise($latest->final_volume);
                } else {
                    $initial = $this->volume($data['initial_volume'] ?? null, 'initial_volume', 'initial');
                }

                $this->assertOrder($initial, $final);

                $reading = new DistSivReading([
                    'region_id' => $district->region_id,
                    'district_id' => $district->id,
                    'period_month' => $month->toDateString(),
                    'initial_volume' => $initial,
                    'final_volume' => $final,
                    'recorded_by_user_id' => $actor->id,
                ]);
                $reading->forceFill([
                    'live_period' => $month->toDateString(),
                    'volume_supplied' => $this->supplied($initial, $final),
                    'lock_version' => 1,
                ])->save();

                AuditLog::record('distribution.record_siv', self::MODULE, DistSivReading::class, $reading->id, null, [
                    'district_id' => $district->id,
                    'period' => $month->format('Y-m'),
                    'fields' => $latest ? ['final_volume'] : ['initial_volume', 'final_volume'],
                ]);

                return $reading;
            }));
        } catch (UniqueConstraintViolationException) {
            // Two people saving the same district and month at once: the database kept the first.
            throw ValidationException::withMessages(['period_month' => $month->format('F Y').' is already recorded for this district.']);
        }
    }

    /**
     * Changes the district's latest month. Final may change; Initial only on the district's very first reading (otherwise it
     * stays the previous month's Final).
     *
     * @param  array{initial_volume?: mixed, final_volume?: mixed}  $data
     */
    public function update(User $actor, int|string $readingId, array $data, int $openedVersion): DistSivReading
    {
        $this->guard($actor);
        $this->scope->findReading($actor, $readingId);

        $final = $this->volume($data['final_volume'] ?? null, 'final_volume', 'final');

        return $this->bumped(DB::transaction(function () use ($actor, $readingId, $data, $final, $openedVersion): DistSivReading {
            [$district, $reading] = $this->lockLatestReading($actor, $readingId);

            if ((int) $reading->lock_version !== $openedVersion) {
                throw new SivConflictException;
            }

            $initial = $this->isFirst($reading)
                ? $this->volume($data['initial_volume'] ?? null, 'initial_volume', 'initial')
                : Volume::normalise($reading->initial_volume);

            $this->assertOrder($initial, $final);

            $changed = array_keys(array_filter([
                'initial_volume' => Volume::compare($initial, Volume::normalise($reading->initial_volume)) !== 0,
                'final_volume' => Volume::compare($final, Volume::normalise($reading->final_volume)) !== 0,
            ]));

            if ($changed === []) {
                return $reading;
            }

            $reading->forceFill([
                'initial_volume' => $initial,
                'final_volume' => $final,
                'volume_supplied' => $this->supplied($initial, $final),
                'lock_version' => (int) $reading->lock_version + 1,
                'updated_by_user_id' => $actor->id,
            ])->save();

            AuditLog::record('distribution.update_siv', self::MODULE, DistSivReading::class, $reading->id, null, [
                'district_id' => $district->id,
                'period' => $reading->period_month->format('Y-m'),
                'fields' => $changed,
            ]);

            return $reading;
        }));
    }

    /** Voids the district's latest month. The row stays (marked voided, with the reason) and the month is free again. */
    public function void(User $actor, int|string $readingId, mixed $reason, ?int $openedVersion = null): DistSivReading
    {
        $this->guard($actor);
        $this->scope->findReading($actor, $readingId);

        $reason = trim((string) $reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give the reason for voiding this month.']);
        }

        if (mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Keep the reason to 500 characters or fewer.']);
        }

        return $this->bumped(DB::transaction(function () use ($actor, $readingId, $reason, $openedVersion): DistSivReading {
            [$district, $reading] = $this->lockLatestReading($actor, $readingId);

            if ($openedVersion !== null && (int) $reading->lock_version !== $openedVersion) {
                throw new SivConflictException;
            }

            $reading->forceFill([
                'voided_at' => now(),
                'voided_by_user_id' => $actor->id,
                'void_reason' => $reason,
                'live_period' => null,
                'lock_version' => (int) $reading->lock_version + 1,
            ])->save();

            // The district, the period and ids only: the reason stays on the row, never in the audit trail.
            AuditLog::record('distribution.void_siv', self::MODULE, DistSivReading::class, $reading->id, null, [
                'district_id' => $district->id,
                'period' => $reading->period_month->format('Y-m'),
            ]);

            return $reading;
        }));
    }

    // ------------------------------------------------------------------ helpers

    /** After the commit: the region's SIV books changed, so anything cached from SIV (NRW) is read again. */
    protected function bumped(DistSivReading $reading): DistSivReading
    {
        DistributionBooksVersion::touch((int) $reading->region_id);

        return $reading;
    }

    protected function guard(User $actor): void
    {
        abort_unless($this->scope->can($actor, 'distribution.record_siv'), 403, 'You do not have permission to record supply input volumes.');
    }

    /** @return Builder<DistSivReading> */
    protected function liveOf(District $district): Builder
    {
        return DistSivReading::query()->live()->where('district_id', $district->id);
    }

    protected function after(?DistSivReading $reading): ?Carbon
    {
        return $reading?->period_month->copy()->startOfMonth()->addMonthNoOverflow();
    }

    /** Re-reads the district inside the actor's reach, locked, and checks the actor may write there. */
    protected function lockDistrict(User $actor, int|string $districtId): District
    {
        $district = $this->scope->districts($actor)->whereKey($districtId)->lockForUpdate()->firstOrFail();

        return $this->scope->authorizeWrite($actor, $district);
    }

    /**
     * The reading (inside the actor's reach), its district locked and authorised for writing, and a check that it is the
     * district's latest live month.
     *
     * @return array{0: District, 1: DistSivReading}
     */
    protected function lockLatestReading(User $actor, int|string $readingId): array
    {
        $found = $this->scope->findReading($actor, $readingId);
        $district = $this->lockDistrict($actor, $found->district_id);
        $reading = DistSivReading::query()->where('district_id', $district->id)->whereKey($found->id)->lockForUpdate()->firstOrFail();

        if ($reading->isVoided()) {
            throw new SivConflictException;
        }

        $latest = $this->liveOf($district)->orderByDesc('period_month')->lockForUpdate()->first();

        if (! $latest || ! $latest->is($reading)) {
            throw ValidationException::withMessages(['reading' => 'Only the latest month of this district'
                .($latest ? ' ('.$latest->period_month->format('F Y').')' : '')
                .' can be changed or voided, so its months stay continuous.']);
        }

        return [$district, $reading];
    }

    protected function month(mixed $value): Carbon
    {
        $text = trim((string) ($value instanceof \DateTimeInterface ? $value->format('Y-m') : $value));

        if (preg_match('/^(\d{4})-(\d{2})(?:-\d{2})?$/', $text, $parts) && (int) $parts[2] >= 1 && (int) $parts[2] <= 12) {
            return Carbon::create((int) $parts[1], (int) $parts[2], 1)->startOfDay();
        }

        throw ValidationException::withMessages(['period_month' => 'Choose the month this reading is for.']);
    }

    protected function volume(mixed $input, string $field, string $label): string
    {
        if ($input === null || trim((string) $input) === '') {
            throw ValidationException::withMessages([$field => "Enter the {$label} volume."]);
        }

        return Volume::parse($input)
            ?? throw ValidationException::withMessages([$field => 'The '.$label.' volume is not a valid number. '.Volume::INPUT_HINT]);
    }

    protected function assertOrder(string $initial, string $final): void
    {
        if (Volume::compare($final, $initial) < 0) {
            throw ValidationException::withMessages(['final_volume' => 'The final volume ('.Volume::format($final, 3).' m3) cannot be less than the initial volume ('.Volume::format($initial, 3).' m3).']);
        }
    }
}
