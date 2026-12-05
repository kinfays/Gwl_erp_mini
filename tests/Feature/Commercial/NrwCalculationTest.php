<?php

namespace Tests\Feature\Commercial;

use App\Models\DistSivReading;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\NrwService;
use App\Services\Distribution\DistributionBooksVersion;
use App\Services\Distribution\SupplyReader;
use Illuminate\Support\Facades\DB;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * NRW arithmetic and statuses (NrwService, the only calculation). Every expected figure is worked out by hand in the test.
 */
class NrwCalculationTest extends NrwTestCase
{
    public function test_nrw_m3_and_percent_use_the_all_segment_and_the_stored_supply(): void
    {
        $this->publishMonth($this->nrwMonth());
        // Amasaman July: 1,000 -> 1,100 = 100 m3 supplied.
        $this->recordSiv($this->amasaman, '2026-07', '1100', '1000');

        $row = $this->rowOf($this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07'), $this->amasaman);

        $this->assertSame(NrwService::OK, $row['status']);
        $this->assertSame('100.000', $row['supplied_m3']);
        // All customers (Private + Government): 10 + 10 + 10 = 30 m3. Private only would be 20 m3 and NRW 80 %.
        $this->assertSame('30.000', $row['billed_m3']);
        $this->assertSame('70.000', $row['nrw_m3']);
        $this->assertSame(70.0, $row['nrw_pct']);
        $this->assertSame(30.0, $row['billed_per_100_supplied']);
        // GH¢ 324 billed for 30 m3 = 1,080 pesewas a m3; 70 m3 lost x 32,400 / 30 = 75,600 pesewas.
        $this->assertSame(1080, $row['billed_rate']);
        $this->assertSame(75600, $row['value_lost']);
        $this->assertSame(0.0, $row['estimated_share']);
        $this->assertFalse($row['negative']);
    }

    public function test_a_not_counted_customer_never_reaches_nrw(): void
    {
        // The same month plus a 651 fee customer with 50 m3 on Amasaman 4602: it is kept but never counted.
        $this->publishMonth($this->nrwMonth()->route('AMASAMAN', '4602', [BillingWorkbook::customer('100000000099', ['service_category' => '651', 'consume' => 50, 'bill_month' => 'Jul-2026'])]));
        $this->recordSiv($this->amasaman, '2026-07', '1100', '1000');

        $row = $this->rowOf($this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07'), $this->amasaman);

        $this->assertSame('30.000', $row['billed_m3'], 'Private + Government only: the 50 m3 of the Not counted fee is left out');
        $this->assertSame(70.0, $row['nrw_pct']);
    }

    public function test_the_estimated_share_is_the_billing_analytics_share_of_customers(): void
    {
        $this->publishMonth($this->nrwMonth());
        $this->recordSiv($this->darkuman, '2026-07', '200', '100');

        $row = $this->rowOf($this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07'), $this->darkuman);

        // One customer, one ESTIMATED bill: 100 %. 100 supplied - 40 billed = 60 m3, 60 %.
        $this->assertSame(100.0, $row['estimated_share']);
        $this->assertSame('60.000', $row['nrw_m3']);
        $this->assertSame(60.0, $row['nrw_pct']);
    }

    public function test_supplied_is_the_stored_volume_supplied_never_final_minus_initial(): void
    {
        $this->publishMonth($this->nrwMonth());
        $reading = $this->recordSiv($this->amasaman, '2026-07', '1100', '1000');
        // A stored value that is NOT final - initial: NRW must show it as it is.
        DB::table('dist_siv_readings')->where('id', $reading->id)->update(['volume_supplied' => '90.000']);
        DistributionBooksVersion::touch($this->accraWest->id);

        $row = $this->rowOf($this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07'), $this->amasaman);

        $this->assertSame('90.000', $row['supplied_m3']);
        $this->assertSame('60.000', $row['nrw_m3']);

        // The Commercial side never reads the SIV table nor works the volume out itself.
        foreach (['app/Services/Commercial', 'app/Livewire/Commercial', 'app/Http/Controllers/Commercial'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($folder), \FilesystemIterator::SKIP_DOTS)) as $file) {
                $code = file_get_contents($file->getPathname());
                $this->assertStringNotContainsString('dist_siv_readings', $code, $file->getPathname());
                $this->assertStringNotContainsString('DistSivReading', $code, $file->getPathname());
                $this->assertStringNotContainsString('final_volume', $code, $file->getPathname());
            }
        }
    }

    public function test_null_percent_on_zero_or_missing_supply_and_a_negative_nrw_is_kept_and_flagged(): void
    {
        $this->publishMonth($this->nrwMonth());
        // Sowutuom: 15 m3 supplied, 20 billed: -5 m3, -33.3 %. Odorkor: no SIV at all.
        $this->recordSiv($this->sowutuom, '2026-07', '515', '500');
        // Darkuman: Final = Initial, nothing supplied.
        $this->recordSiv($this->darkuman, '2026-07', '700', '700');

        $report = $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07');
        $sowutuom = $this->rowOf($report, $this->sowutuom);
        $darkuman = $this->rowOf($report, $this->darkuman);
        $odorkor = $this->rowOf($report, $this->odorkor);

        $this->assertSame(NrwService::OK, $sowutuom['status']);
        $this->assertSame('-5.000', $sowutuom['nrw_m3'], 'never clipped to 0');
        $this->assertSame(-33.3, $sowutuom['nrw_pct']);
        $this->assertTrue($sowutuom['negative']);
        $this->assertNull($sowutuom['value_lost'], 'no value of water lost when NRW is not above zero');

        $this->assertSame(NrwService::SUPPLY_NOT_POSITIVE, $darkuman['status']);
        $this->assertSame('-40.000', $darkuman['nrw_m3'], 'still shown');
        $this->assertNull($darkuman['nrw_pct'], 'zero denominator');
        $this->assertNull($darkuman['billed_per_100_supplied']);

        $this->assertSame(NrwService::NO_SUPPLY, $odorkor['status']);
        $this->assertNull($odorkor['supplied_m3'], 'not entered is not zero');
        $this->assertNull($odorkor['nrw_pct']);
        $this->assertSame('10.000', $odorkor['billed_m3'], 'the side that exists is still shown');
    }

    public function test_each_status_and_the_order_they_win_in(): void
    {
        $nrw = $this->nrw();
        $billing = ['sales' => '30', 'billing' => 32400, 'estimated' => 0, 'accounts' => 3];
        $supply = fn (?string $supplied, ?string $initial = '100', ?string $previous = null) => [
            'status' => $supplied === null ? SupplyReader::NOT_ENTERED : SupplyReader::ENTERED,
            'volume_supplied' => $supplied, 'initial' => $supplied === null ? null : $initial, 'final' => null, 'previous_final' => $previous,
        ];

        $this->assertSame([NrwService::NO_SUPPLY, NrwService::NO_BILLING, NrwService::SUPPLY_NOT_POSITIVE, NrwService::READING_GAP, NrwService::OK], NrwService::STATUS_ORDER);

        // no_supply wins over everything (no supply and no billing).
        $this->assertSame(NrwService::NO_SUPPLY, $nrw->evaluate(null, null)['status']);
        $this->assertSame(NrwService::NO_SUPPLY, $nrw->evaluate($supply(null), $billing)['status']);
        // no_billing wins over a zero supply with a gap.
        $this->assertSame(NrwService::NO_BILLING, $nrw->evaluate($supply('0', '100', '90'), null)['status']);
        // supply_not_positive wins over a gap; a negative supply too.
        $this->assertSame(NrwService::SUPPLY_NOT_POSITIVE, $nrw->evaluate($supply('0', '100', '90'), $billing)['status']);
        $negative = $nrw->evaluate($supply('-5'), $billing);
        $this->assertSame(NrwService::SUPPLY_NOT_POSITIVE, $negative['status']);
        $this->assertSame('-35.000', $negative['nrw_m3']);
        $this->assertNull($negative['nrw_pct']);
        // reading_gap: Initial 100 against the previous Final 90; within the tolerance it is no gap.
        $this->assertSame(NrwService::READING_GAP, $nrw->evaluate($supply('100', '100', '90'), $billing)['status']);
        $this->assertSame(NrwService::OK, $nrw->evaluate($supply('100', '100.005', '100'), $billing)['status']);
        // No previous month: no gap.
        $this->assertSame(NrwService::OK, $nrw->evaluate($supply('100', '100', null), $billing)['status']);
    }

    public function test_no_billing_and_a_broken_chain_through_the_real_services(): void
    {
        $this->publishMonth($this->nrwMonth());
        $this->recordSiv($this->amasaman, '2026-07', '1100', '1000');
        $this->recordSiv($this->amasaman, '2026-08', '1250');
        // Sowutuom: a first month (no previous month, so no gap) and a second whose Initial was changed directly in the
        // database (as data loaded before the one-meter rule could be).
        $this->recordSiv($this->sowutuom, '2026-07', '515', '500');
        $second = $this->recordSiv($this->sowutuom, '2026-08', '540');
        DB::table('dist_siv_readings')->where('id', $second->id)->update(['initial_volume' => '520.000', 'volume_supplied' => '20.000']);

        $july = $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07');
        $this->assertSame(NrwService::OK, $this->rowOf($july, $this->sowutuom)['status'], 'first month: no gap');

        // August has SIV but no billing upload.
        $august = $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-08');
        $this->assertSame('2026-08', $august['month']);
        $this->assertSame(NrwService::NO_BILLING, $this->rowOf($august, $this->amasaman)['status']);
        $this->assertSame('150.000', $this->rowOf($august, $this->amasaman)['supplied_m3']);

        $this->publishMonth($this->nrwMonth('August-2026 - August-2026'));
        $august = $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-08');
        $sowutuom = $this->rowOf($august, $this->sowutuom);
        $this->assertSame(NrwService::OK, $this->rowOf($august, $this->amasaman)['status'], 'unbroken chain');
        $this->assertSame(NrwService::READING_GAP, $sowutuom['status']);
        // Still shown, never corrected: 20 supplied - 20 billed.
        $this->assertSame('20.000', $sowutuom['supplied_m3']);
        $this->assertSame('0.000', $sowutuom['nrw_m3']);
        $this->assertSame(0.0, $sowutuom['nrw_pct']);
    }

    public function test_the_join_is_by_district_id_whatever_the_names(): void
    {
        // SIV says "Darkuman/ Gbawe District", the billing file says DARKUMAN/GBAWE: same district id, one row.
        $this->publishMonth($this->nrwMonth());
        $this->recordSiv($this->darkuman, '2026-07', '200', '100');

        $report = $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07');

        $this->assertSame(1, collect($report['rows'])->where('district_id', $this->darkuman->id)->count());
        $row = $this->rowOf($report, $this->darkuman);
        $this->assertSame('Darkuman/ Gbawe District', $row['name']);
        $this->assertSame('100.000', $row['supplied_m3']);
        $this->assertSame('40.000', $row['billed_m3']);
    }

    public function test_the_region_total_adds_the_ok_districts_only(): void
    {
        $this->publishMonth($this->nrwMonth());
        $this->recordSiv($this->amasaman, '2026-07', '1100', '1000'); // ok: 100 / 30
        $this->recordSiv($this->sowutuom, '2026-07', '540', '500');   // ok: 40 / 20
        $this->recordSiv($this->darkuman, '2026-07', '700', '700');   // supply_not_positive: left out
        // Odorkor: no_supply, left out.

        $total = $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07')['total'];

        $this->assertSame(2, $total['ok_count']);
        $this->assertSame(4, $total['count']);
        $this->assertSame('140.000', $total['supplied_m3']);
        $this->assertSame('50.000', $total['billed_m3']);
        $this->assertSame('90.000', $total['nrw_m3']);
        // 90 / 140 = 64.29 %.
        $this->assertSame(64.3, $total['nrw_pct']);
        // (32,400 + 20,800) / 50 = 1,064 pesewas a m3; 90 x 53,200 / 50 = 95,760 pesewas.
        $this->assertSame(1064, $total['billed_rate']);
        $this->assertSame(95760, $total['value_lost']);
    }

    public function test_the_trend_has_gaps_for_months_that_are_not_ok_and_a_complete_rolling_average(): void
    {
        foreach (['July', 'August', 'September'] as $name) {
            $this->publishMonth($this->nrwMonth($name.'-2026 - '.$name.'-2026'));
        }

        $this->recordSiv($this->amasaman, '2026-07', '1100', '1000'); // 100 supplied, NRW 70
        $this->recordSiv($this->amasaman, '2026-08', '1150');         // 50 supplied, NRW 20
        $this->recordSiv($this->amasaman, '2026-09', '1300');         // 150 supplied, NRW 120

        $trend = $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-09')['trend'];
        $points = collect($trend['districts'][$this->amasaman->id])->keyBy('month');

        $this->assertCount(12, $trend['months']);
        $this->assertSame('2025-10', $trend['months'][0]);
        $this->assertSame(NrwService::NO_SUPPLY, $points['2026-06']['status']);
        $this->assertNull($points['2026-06']['nrw_pct'], 'a gap, not 0');
        $this->assertNotNull($points['2026-06']['reason']);
        $this->assertSame(70.0, $points['2026-07']['nrw_pct']);
        $this->assertSame(40.0, $points['2026-08']['nrw_pct']);
        $this->assertSame(80.0, $points['2026-09']['nrw_pct']);
        $this->assertNull($points['2026-08']['rolling_pct'], 'needs three OK months');
        // (70 + 20 + 120) / (100 + 50 + 150) = 210 / 300 = 70 %.
        $this->assertSame(70.0, $points['2026-09']['rolling_pct']);

        $region = collect($trend['region'])->keyBy('month');
        $this->assertSame('none', $region['2026-06']['status']);
        $this->assertSame(80.0, $region['2026-09']['nrw_pct']);
    }

    public function test_the_default_month_is_the_latest_with_both_sides(): void
    {
        $this->publishMonth($this->nrwMonth());
        $this->recordSiv($this->amasaman, '2026-07', '1100', '1000');
        $this->recordSiv($this->amasaman, '2026-08', '1150'); // SIV only

        $report = $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL);

        $this->assertSame('2026-07', $report['month']);
        $this->assertSame(['2026-08', '2026-07'], $report['months']);
    }

    public function test_existing_commercial_figures_are_untouched_by_nrw(): void
    {
        $this->publishMonth($this->nrwMonth());
        $kpi = app(CommercialKpiService::class);
        $before = $kpi->overview($this->rcom(), '2026-07', 'all');

        $this->recordSiv($this->amasaman, '2026-07', '1100', '1000');
        $this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07');

        $this->assertSame($before, $kpi->overview($this->rcom(), '2026-07', 'all'));
        $this->assertSame(1, DistSivReading::query()->count());
    }
}
