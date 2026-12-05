<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\Trends;
use App\Models\ComCategoryFact;
use App\Models\ComRouteFact;
use App\Services\Commercial\BillingUploadService;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\FactReader;
use App\Services\Commercial\TargetService;
use App\Services\Commercial\TrendService;
use App\Services\Commercial\Vocabulary;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * Trends and insights (docs/23 section 6): the renamed columns, the arrows after the values, the month's efficiency, the two
 * estimates (bill status ESTIMATED = system generated, ESTIMATE = no meter or faulty meter) with "billed this month" and its
 * share of the group's billing, the split migration and rebuild, and the combined "billed on an estimate" share.
 *
 * Every month: four Private customers on Amasaman 4601, each billed GH¢ 108 (one REGULAR, one ESTIMATED on a working meter,
 * one ESTIMATE on a faulty meter, one ESTIMATED on no meter); July adds a fifth, UNBILLED (billed nothing).
 */
class TrendsInsightsTest extends CommercialTestCase
{
    private function trends(): TrendService
    {
        return app(TrendService::class);
    }

    private function month(string $name, bool $unbilled = false): BillingWorkbook
    {
        $customers = [
            BillingWorkbook::customer('100000000001'),
            BillingWorkbook::customer('100000000002', ['bill_status' => 'ESTIMATED', 'meter_status' => 'W']),
            BillingWorkbook::customer('100000000003', ['bill_status' => 'ESTIMATE', 'meter_status' => 'F']),
            BillingWorkbook::customer('100000000004', ['bill_status' => 'ESTIMATED', 'meter_status' => 'N']),
        ];

        if ($unbilled) {
            $customers[] = BillingWorkbook::customer('100000000005', ['bill_status' => 'UNBILLED', 'water_charge' => 0, 'rural_water' => 0, 'fire_fighting' => 0, 'service_charge' => 0]);
        }

        return BillingWorkbook::make()->period($name.'-2026 - '.$name.'-2026')->route('AMASAMAN', '4601', $customers);
    }

    private function threeMonths(): void
    {
        $this->publishMonth($this->month('May'));
        $this->publishMonth($this->month('June'));
        $this->publishMonth($this->month('July', true));
    }

    public function test_the_two_estimates_are_defined_once_by_the_bill_status(): void
    {
        $this->assertSame('Estimate (System Generated)', Vocabulary::ESTIMATES['ESTIMATED']['label']);
        $this->assertSame('Estimate (No meter or Faulty Meter)', Vocabulary::ESTIMATES['ESTIMATE']['label']);
        $this->assertStringContainsString('working meter', Vocabulary::ESTIMATES['ESTIMATED']['info']);
        $this->assertStringContainsString('number of people', Vocabulary::ESTIMATES['ESTIMATE']['info']);
        $this->assertSame('ESTIMATE', Vocabulary::billStatus(' estimate '));
        $this->assertSame('ESTIMATED', Vocabulary::billStatus('Estimated'));
        $this->assertTrue(Vocabulary::isEstimated('ESTIMATE'));
        $this->assertTrue(Vocabulary::isEstimated('ESTIMATED'), 'billed on an estimate = either');
        $this->assertTrue(Vocabulary::isEstimateNoMeter('ESTIMATE'));
        $this->assertFalse(Vocabulary::isEstimateNoMeter('ESTIMATED'));
        $this->assertTrue(Vocabulary::isEstimateSystem('ESTIMATED'));

        $this->threeMonths();
        $quality = collect($this->trends()->trends($this->rcom(), '2026-07', 'private')['quality']['rows'])->keyBy('key');

        // The bill status decides, never the meter: the ESTIMATED bill on no meter is still "system generated".
        $this->assertSame(2, $quality['estimate_system']['customers']);
        $this->assertSame(1, $quality['estimate_no_meter']['customers']);
        $this->assertSame(3, $quality['estimated']['customers'], 'both together');
        $this->assertSame(1, $quality['unbilled']['customers']);
        $this->assertSame(Vocabulary::ESTIMATES['ESTIMATE']['info'], $quality['estimate_no_meter']['info']);
    }

    public function test_billed_this_month_and_its_share_of_the_same_total(): void
    {
        $this->threeMonths();
        $t = $this->trends()->trends($this->rcom(), '2026-07', 'private');
        $quality = collect($t['quality']['rows'])->keyBy('key');

        // July: four bills of GH¢ 108 = GH¢ 432 for the group; the unbilled account was billed nothing.
        $this->assertSame(43200, $t['quality']['billing']);
        $this->assertSame(21600, $quality['estimate_system']['billed']);
        $this->assertSame(50.0, $quality['estimate_system']['value_share'], '216 of 432');
        $this->assertSame(10800, $quality['estimate_no_meter']['billed']);
        $this->assertSame(25.0, $quality['estimate_no_meter']['value_share']);
        $this->assertSame(32400, $quality['estimated']['billed']);
        $this->assertSame(75.0, $quality['estimated']['value_share']);
        $this->assertSame(0, $quality['unbilled']['billed']);
        $this->assertSame(0.0, $quality['unbilled']['value_share']);
        $this->assertSame(20.0, $quality['unbilled']['customer_share'], '1 of 5 customers');

        // Meter health: billed this month and the share of the SAME total.
        $meters = collect($t['meters'])->keyBy('code');
        $this->assertSame(21600, $meters['W']['billing']);
        $this->assertSame(50.0, $meters['W']['billing_share']);
        $this->assertSame(25.0, $meters['F']['billing_share']);
        $this->assertSame(100.0, array_sum(array_column($t['meters'], 'billing_share')), 'the rows share one total');

        // A zero total: no share ("-"), never 0 and never an error.
        $zero = $this->trends()->quality(FactReader::empty());
        $this->assertNull(collect($zero['rows'])->firstWhere('key', 'estimated')['value_share']);
    }

    public function test_the_headline_columns_arrows_and_efficiency(): void
    {
        $rcom = $this->rcom();
        $this->threeMonths();
        app(TargetService::class)->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['billing' => '432']]]);

        $t = $this->trends()->trends($rcom, '2026-07', 'private');
        $billing = $t['headline']['billing'];
        $sales = $t['headline']['sales'];

        $this->assertSame(100.0, $billing['efficiency'], 'July: GH¢ 432 against GH¢ 432 (CommercialKpiService)');
        $this->assertSame(0.0, $billing['efficiency_points'], 'June was 100% too');
        $this->assertSame('steady', $billing['efficiency_arrow']);
        $this->assertNull($sales['efficiency'], 'no sales target: blank, never 0');
        $this->assertNull($sales['efficiency_arrow']);
        $this->assertSame(0.0, $billing['change']);
        $this->assertSame('steady', $billing['change_arrow']);
        $this->assertNull($billing['last_year_arrow'], 'July 2025 was never uploaded');
        $this->assertNull($billing['now_arrow'], 'needs three months before it');
        $this->assertArrayNotHasKey('direction', $billing, 'Direction is gone');

        // The arrow rule (unchanged: steady within 2%).
        $this->assertSame('up', $this->trends()->arrow(2.1));
        $this->assertSame('steady', $this->trends()->arrow(-2.0));
        $this->assertSame('down', $this->trends()->arrow(-2.1));

        $html = Livewire::actingAs($rcom)->withQueryParams(['month' => '2026-07'])->test(Trends::class)->html();

        $this->assertMatchesRegularExpression('/This month<\/th>\s*<th[^>]*>Efficiency<\/th>\s*<th[^>]*>Against last month<\/th>\s*<th[^>]*>Against same month last year<\/th>/', $html, 'Efficiency right after This month');
        foreach (['Direction', 'On last month', 'Same month last year</th>', 'Of the year\'s target', 'Going up', 'Estimated because the meter', 'Estimated bills'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, $gone);
        }
        foreach (['Estimate (System Generated)', 'Estimate (No meter or Faulty Meter)', 'Billed on an estimate', 'Billed this month (GH¢)', '% of value', 'Total Arrears (GH¢)'] as $label) {
            $this->assertStringContainsString($label, $html, $label);
        }

        // The arrow comes AFTER the value it belongs to (here the efficiency and the change against last month).
        // (Livewire puts its <!--[if BLOCK]--> markers between them.)
        $marks = '(\s|<!--.*?-->)*';
        $this->assertMatchesRegularExpression('/100\.0%<\/span>'.$marks.'<span class="com-arrow com-trend-arrow is-flat"/', $html, 'the efficiency arrow follows the value');
        $this->assertMatchesRegularExpression('/>0\.0%'.$marks.'<span class="com-arrow com-trend-arrow is-flat"/', $html, 'the change arrow follows the value');
    }

    public function test_old_months_are_not_split_until_uploaded_again_and_the_migration_fixes_the_flags(): void
    {
        $rcom = $this->rcom();
        $upload = $this->publishMonth($this->month('July', true));
        $this->assertTrue($upload->fresh()->estimates_split);

        // A month read before the split: its rows held ESTIMATED for both, so the rebuild never guesses.
        DB::table('com_uploads')->where('id', $upload->id)->update(['estimates_split' => false]);
        DB::table('com_customer_months')->where('upload_id', $upload->id)->where('bill_status', 'ESTIMATE')->update(['bill_status' => 'ESTIMATED']);
        $result = app(BillingUploadService::class)->rebuildFacts($upload->id);
        $this->assertSame('rebuilt', $result[0]['status'], json_encode($result));

        $fact = ComCategoryFact::query()->where('upload_id', $upload->id)->sole();
        $this->assertNull($fact->estimate_no_meter_count, 'not split: blank, never a guess');
        $this->assertNull($fact->estimate_system_billing);
        $this->assertSame(3, (int) $fact->estimated_count, 'billed on an estimate is still complete');
        $this->assertSame(32400, (int) $fact->estimated_billing);
        $this->assertSame(0, (int) ComRouteFact::query()->where('upload_id', $upload->id)->sole()->unbilled_billing);

        $t = $this->trends()->trends($rcom, '2026-07', 'private');
        $this->assertFalse($t['quality']['split']);
        $quality = collect($t['quality']['rows'])->keyBy('key');
        $this->assertNull($quality['estimate_system']['customers']);
        $this->assertNull($quality['estimate_system']['value_share']);
        $this->assertSame(3, $quality['estimated']['customers']);
        Livewire::actingAs($rcom)->test(Trends::class)->assertSee('Upload the month again to split them');

        // The migration: a DISO row flagged disconnected under the old list is cleared; DISC / DISN are flagged.
        DB::table('com_customer_months')->where('upload_id', $upload->id)->where('account_no', '100000000001')->update(['account_status' => 'DISO', 'is_disconnected' => true]);
        DB::table('com_customer_months')->where('upload_id', $upload->id)->where('account_no', '100000000002')->update(['account_status' => 'disn', 'is_disconnected' => false]);
        (require database_path('migrations/2026_12_01_000001_split_commercial_estimates_and_disconnected_list.php'))->up();
        $flags = DB::table('com_customer_months')->where('upload_id', $upload->id)->pluck('is_disconnected', 'account_no');
        $this->assertFalse((bool) $flags['100000000001'], 'DISO is not disconnected');
        $this->assertTrue((bool) $flags['100000000002'], 'disn is');
    }

    public function test_the_combined_billed_on_an_estimate_share_is_unchanged(): void
    {
        $this->publishMonth($this->month('July', true));
        $row = collect(app(CommercialKpiService::class)->overview($this->rcom(), '2026-07', 'private')['districts'])->firstWhere('district_id', $this->amasaman->id);

        // Both estimates together over the customers, as before (3 of 5): the share NRW, the Overview and the Dashboard use.
        $this->assertSame(60.0, $row['estimated_share']);
        $this->assertSame(3, $row['figures']['estimated']);
        $this->assertSame(60.0, collect($this->trends()->trends($this->rcom(), '2026-07', 'private')['series'])->last()['estimated_share']);
    }
}
