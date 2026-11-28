<?php

namespace Tests\Feature\Distribution;

use App\Models\DistSivReading;
use App\Services\Distribution\SivConflictException;
use App\Services\Distribution\SivService;
use App\Services\Distribution\Volume;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class SivServiceTest extends DistributionTestCase
{
    // ------------------------------------------------------------------ calculation

    public function test_volume_supplied_is_final_minus_initial_to_three_decimals_including_the_october_case(): void
    {
        $readings = $this->recordAmasaman($this->officer());

        foreach (self::AMASAMAN as $i => [$month, $initial, $final, $supplied]) {
            $reading = $readings[$i]->fresh();
            $this->assertSame($month, $reading->period_month->format('Y-m'));
            $this->assertSame(Volume::normalise($initial), $reading->initial_volume);
            $this->assertSame(Volume::normalise($final), $reading->final_volume);
            $this->assertSame($supplied, $reading->volume_supplied);
            $this->assertSame($this->amasaman->id, $reading->district_id);
            $this->assertSame($this->accraWest->id, $reading->region_id, 'region copied from the district');
        }

        $this->assertSame('61569.632', $this->siv()->supplied('3874954.22', '3936523.852'));
    }

    public function test_the_year_total_adds_the_stored_months_exactly_and_unrecorded_is_not_zero(): void
    {
        $this->recordAmasaman($this->officer());

        $table = $this->siv()->yearTable($this->amasaman, 2026);

        $this->assertSame('244329.782', $table['total']);
        $this->assertSame(4, $table['recorded']);
        $this->assertCount(12, $table['rows']);
        $this->assertNull($table['rows'][5]['reading'], 'June is not recorded');
        $this->assertTrue($table['rows'][10]['is_next'], 'November is the next month to enter');
        $this->assertTrue($table['rows'][9]['is_latest'], 'October is the latest month');

        $this->assertNull($this->siv()->yearTable($this->sowutuom, 2026)['total'], 'nothing recorded is null, never 0');
    }

    public function test_volumes_parse_with_thousands_separators_and_display_with_two_decimals(): void
    {
        $this->assertSame('3936523.852', Volume::parse('3,936,523.852'));
        $this->assertSame('3747241.440', Volume::parse(' 3 747 241.44 '));
        $this->assertNull(Volume::parse('1,23'));
        $this->assertNull(Volume::parse('1.2345'), 'more than 3 decimals is refused, never rounded');
        $this->assertNull(Volume::parse('-5'));
        $this->assertNull(Volume::parse('1234567890123'), 'beyond decimal(15,3)');

        $this->assertSame('3,936,523.85', Volume::format('3936523.852'));
        $this->assertSame('61,569.63', Volume::format('61569.632'));
        $this->assertSame('0.01', Volume::format('0.005'), 'half up');
    }

    public function test_a_final_below_the_initial_is_refused(): void
    {
        $officer = $this->officer();
        $this->actingAs($officer);

        try {
            $this->siv()->record($officer, $this->amasaman->id, ['period_month' => '2026-07', 'initial_volume' => '3,692,194.07', 'final_volume' => '3,692,194.06']);
            $this->fail('A final below the initial must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cannot be less than the initial volume', $e->errors()['final_volume'][0]);
        }

        $this->assertSame(0, DistSivReading::query()->count());
    }

    // ------------------------------------------------------------------ the chain, per district

    public function test_the_first_reading_needs_a_typed_initial(): void
    {
        $this->expectException(ValidationException::class);

        $this->siv()->record($this->officer(), $this->amasaman->id, ['period_month' => '2026-07', 'final_volume' => '100']);
    }

    public function test_initial_is_the_districts_previous_final_and_a_typed_one_is_ignored(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer, null, 1);

        $this->assertSame('3747241.440', $this->siv()->prefillInitial($this->amasaman));

        $august = $this->siv()->record($officer, $this->amasaman->id, ['period_month' => '2026-08', 'initial_volume' => '1', 'final_volume' => '3,804,929.72']);

        $this->assertSame('3747241.440', $august->fresh()->initial_volume);
        $this->assertSame('57688.280', $august->fresh()->volume_supplied);
    }

    public function test_two_districts_have_independent_chains(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer);

        // Sowutuom starts on its own first reading, in a month Amasaman has long passed, with its own meter.
        $july = $this->siv()->record($officer, $this->sowutuom->id, ['period_month' => '2026-07', 'initial_volume' => '1,000', 'final_volume' => '1,500.5']);
        $this->assertSame('1000.000', $july->initial_volume);
        $this->assertSame('500.500', $july->volume_supplied);

        try {
            $this->siv()->record($officer, $this->sowutuom->id, ['period_month' => '2026-11', 'final_volume' => '2,000']);
            $this->fail('Sowutuom has its own gap rule.');
        } catch (ValidationException $e) {
            $this->assertSame('Enter August 2026 first.', $e->errors()['period_month'][0]);
        }

        $august = $this->siv()->record($officer, $this->sowutuom->id, ['period_month' => '2026-08', 'final_volume' => '1,600']);
        $this->assertSame('1500.500', $august->initial_volume, 'its own previous Final, not Amasaman\'s');
        $this->assertSame('2026-11', $this->siv()->nextMonth($this->amasaman)->format('Y-m'));
        $this->assertSame('2026-09', $this->siv()->nextMonth($this->sowutuom)->format('Y-m'));
    }

    public function test_a_gap_is_refused_naming_the_missing_month(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer, null, 1);

        try {
            $this->siv()->record($officer, $this->amasaman->id, ['period_month' => '2026-09', 'final_volume' => '3,900,000']);
            $this->fail('A gap must be refused.');
        } catch (ValidationException $e) {
            $this->assertSame('Enter August 2026 first.', $e->errors()['period_month'][0]);
        }
    }

    public function test_a_future_month_is_refused_but_the_current_month_is_allowed(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer);

        $november = $this->siv()->record($officer, $this->amasaman->id, ['period_month' => '2026-11', 'final_volume' => '4,000,000']);
        $this->assertSame('2026-11', $november->period_month->format('Y-m'));

        try {
            $this->siv()->record($officer, $this->amasaman->id, ['period_month' => '2026-12', 'final_volume' => '4,100,000']);
            $this->fail('A future month must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('December 2026 has not started yet', $e->errors()['period_month'][0]);
        }

        $this->expectException(ValidationException::class);
        $this->siv()->record($officer, $this->odorkor->id, ['period_month' => '2027-01', 'initial_volume' => '1', 'final_volume' => '2']);
    }

    public function test_a_duplicate_month_is_refused(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer, null, 2);

        try {
            $this->siv()->record($officer, $this->amasaman->id, ['period_month' => '2026-07', 'final_volume' => '3,747,241.44']);
            $this->fail('A duplicate must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('July 2026 is already recorded', $e->errors()['period_month'][0]);
        }

        $this->assertSame(2, DistSivReading::query()->live()->count());
    }

    public function test_a_month_before_the_districts_first_reading_is_refused(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer, null, 1);

        $this->expectException(ValidationException::class);
        $this->siv()->record($officer, $this->amasaman->id, ['period_month' => '2026-06', 'final_volume' => '3,692,194.07']);
    }

    // ------------------------------------------------------------------ edit and void

    public function test_only_the_districts_latest_month_can_be_edited_and_supplied_is_worked_out_again(): void
    {
        $officer = $this->officer();
        [$july, , , $october] = $this->recordAmasaman($officer);

        try {
            $this->siv()->update($officer, $july->id, ['final_volume' => '3,747,241.50'], 1);
            $this->fail('Only the latest month can be edited.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('(October 2026)', $e->errors()['reading'][0]);
        }

        $updated = $this->siv()->update($officer, $october->id, ['initial_volume' => '1', 'final_volume' => '3,936,600'], 1);

        $this->assertSame('3874954.220', $updated->initial_volume, 'Initial stays the previous Final');
        $this->assertSame('61645.780', $updated->volume_supplied);
        $this->assertSame(2, $updated->lock_version);
    }

    public function test_the_first_reading_may_have_its_initial_edited(): void
    {
        $officer = $this->officer();
        [$july] = $this->recordAmasaman($officer, null, 1);

        $updated = $this->siv()->update($officer, $july->id, ['initial_volume' => '3,692,000', 'final_volume' => '3,747,241.44'], 1);

        $this->assertSame('3692000.000', $updated->initial_volume);
        $this->assertSame('55241.440', $updated->volume_supplied);
    }

    public function test_an_edit_opened_on_an_older_version_is_refused(): void
    {
        $officer = $this->officer();
        [$july] = $this->recordAmasaman($officer, null, 1);
        $this->siv()->update($officer, $july->id, ['initial_volume' => '3692194.07', 'final_volume' => '3747300'], 1);

        $this->expectException(SivConflictException::class);
        $this->siv()->update($officer, $july->id, ['initial_volume' => '3692194.07', 'final_volume' => '3747400'], 1);
    }

    public function test_only_the_latest_month_can_be_voided_and_a_void_frees_the_month(): void
    {
        $officer = $this->officer();
        [, $august, , $october] = $this->recordAmasaman($officer);

        try {
            $this->siv()->void($officer, $august->id, 'Typing error');
            $this->fail('Only the latest month can be voided.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reading', $e->errors());
        }

        $voided = $this->siv()->void($officer, $october->id, 'Meter photo was misread');

        $this->assertNotNull($voided->voided_at);
        $this->assertNull($voided->live_period);
        $this->assertSame('Meter photo was misread', $voided->void_reason);
        $this->assertSame('2026-10', $this->siv()->nextMonth($this->amasaman)->format('Y-m'), 'October is free again');

        $again = $this->siv()->record($officer, $this->amasaman->id, ['period_month' => '2026-10', 'final_volume' => '3,936,523.852']);

        $this->assertSame('61569.632', $again->volume_supplied);
        $this->assertSame(2, DistSivReading::query()->whereDate('period_month', '2026-10-01')->count(), 'the voided row stays');
    }

    public function test_a_void_needs_a_reason(): void
    {
        $officer = $this->officer();
        [$july] = $this->recordAmasaman($officer, null, 1);

        $this->expectException(ValidationException::class);
        $this->siv()->void($officer, $july->id, '   ');
    }

    // ------------------------------------------------------------------ month table

    public function test_the_month_table_lists_every_district_with_its_state_and_totals_only_what_is_entered(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer);
        $this->siv()->record($officer, $this->sowutuom->id, ['period_month' => '2026-08', 'initial_volume' => '100', 'final_volume' => '250.25']);
        $this->siv()->record($officer, $this->sowutuom->id, ['period_month' => '2026-09', 'final_volume' => '300']);

        $districts = $this->scope()->districts($officer)->orderBy('district_name')->get();
        $october = $this->siv()->monthTable($districts, Carbon::create(2026, 10, 1));
        $rows = collect($october['rows'])->keyBy(fn ($row) => $row['district']->district_name);

        $this->assertSame(['Amasaman District', 'Odorkor', 'Sowutuom'], $rows->keys()->all(), 'no Head Office, no regional office');
        $this->assertSame(SivService::ENTERED, $rows['Amasaman District']['state']);
        $this->assertSame(SivService::OPEN, $rows['Sowutuom']['state']);
        $this->assertSame('300.000', $rows['Sowutuom']['prefill']);
        $this->assertSame(SivService::OPEN_FIRST, $rows['Odorkor']['state']);
        $this->assertSame('61569.632', $october['total'], 'only the entered district is counted');
        $this->assertSame(1, $october['entered']);
        $this->assertSame(3, $october['count']);

        $november = collect($this->siv()->monthTable($districts, Carbon::create(2026, 11, 1))['rows'])->keyBy(fn ($row) => $row['district']->district_name);
        $this->assertSame(SivService::BLOCKED, $november['Sowutuom']['state']);
        $this->assertSame('Enter October 2026 first.', $november['Sowutuom']['message']);

        $july = $this->siv()->monthTable($districts, Carbon::create(2026, 7, 1));
        $this->assertSame(SivService::BEFORE_START, collect($july['rows'])->firstWhere('district.district_name', 'Sowutuom')['state']);

        $june = $this->siv()->monthTable($districts, Carbon::create(2026, 6, 1));
        $this->assertNull($june['total'], 'no district entered: no total, never 0');

        $december = $this->siv()->monthTable($districts, Carbon::create(2026, 12, 1));
        $this->assertSame([SivService::FUTURE], collect($december['rows'])->pluck('state')->unique()->values()->all());
    }

    public function test_volume_supplied_cannot_be_mass_assigned(): void
    {
        $this->assertNotContains('volume_supplied', (new DistSivReading)->getFillable());
    }
}
