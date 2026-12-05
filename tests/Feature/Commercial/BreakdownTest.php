<?php

namespace Tests\Feature\Commercial;

use App\Exports\Shared\TitledReportExport;
use App\Livewire\Commercial\Overview;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Commercial\BreakdownService;
use App\Services\Commercial\CommercialExportService;
use App\Services\Commercial\Format;
use App\Services\Commercial\Vocabulary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * The Overview's Breakdown tab (BreakdownService): account status, bill status, consumption bands and the top routes of one
 * month. All data is invented. Every customer below has only a water charge (the other charges are 0), so
 * billing = water charge, collection = paid, balance = previous + water charge - paid. GH¢ amounts:
 *
 *   acct  route          cat  status  bill       m3     charge  prev   paid  -> balance
 *   A01   AMASAMAN 4601  611  ACTB    REGULAR     0        0      0      0       0
 *   A02   AMASAMAN 4601  611  ACTB    REGULAR     5       50    100      0     150
 *   A03   AMASAMAN 4601  611  DISC    ESTIMATED   5.5     60    200      0     260
 *   A04   AMASAMAN 4601  611  DISN    ESTIMATE   10      100      0    150     -50  (a credit)
 *   A05   AMASAMAN 4601  611  DISO    UNBILLED   20      200    300      0     500
 *   A06   AMASAMAN 4601  611  ACTIVE  REGULAR    50      400      0    400       0  (unknown status: Other)
 *   A07   AMASAMAN 4602  611  ACTB    REGULAR   100     1000      0      0    1000
 *   A08   AMASAMAN 4602  611  SUSP    (blank)   500     4000      0   4000       0  (bill Other)
 *   A09   AMASAMAN 4602  611  ACTB    REVERSED  501     5000   1000      0    6000  (bill Other)
 *   A10   AMASAMAN 4602  651  DISC    REGULAR  1000     7777   3333      0   11110  (Not counted: never shown)
 *   A11   AMASAMAN 4602  621  ACTB    REGULAR    10      100      0      0     100  (Government)
 *   S01   SOWUTUOM 4601  611  ACTB    REGULAR    10      100    700      0     800
 *   O01   ODORKOR 2202   611  (blank) REGULAR     0.5     10      0      0      10
 *
 * Private (11 accounts): billing 10,920, collection 4,550, Total Arrears 8,720, credits -50, closing balance 8,670.
 */
class BreakdownTest extends CommercialTestCase
{
    private function service(): BreakdownService
    {
        return app(BreakdownService::class);
    }

    private static function c(string $account, string $status, ?string $bill, float $consume, float $charge, float $prev, float $paid, string $category = '611'): array
    {
        return BillingWorkbook::customer($account, [
            'service_category' => $category,
            'account_status' => $status,
            'bill_status' => $bill ?? '',
            'consume' => $consume,
            'water_charge' => $charge,
            'rural_water' => 0,
            'fire_fighting' => 0,
            'sewage' => 0,
            'service_charge' => 0,
            'previous_balance' => $prev,
            'paid_this_month' => $paid,
        ]);
    }

    private function publishSample(): User
    {
        $rcom = $this->rcom();
        $this->publishMonth(BillingWorkbook::make()->period('July-2026 - July-2026')
            ->route('AMASAMAN', '4601', [
                self::c('900000000001', 'ACTB', 'REGULAR', 0, 0, 0, 0),
                self::c('900000000002', 'ACTB', 'REGULAR', 5, 50, 100, 0),
                self::c('900000000003', 'DISC', 'ESTIMATED', 5.5, 60, 200, 0),
                self::c('900000000004', 'DISN', 'ESTIMATE', 10, 100, 0, 150),
                self::c('900000000005', 'DISO', 'UNBILLED', 20, 200, 300, 0),
                self::c('900000000006', 'ACTIVE', 'REGULAR', 50, 400, 0, 400),
            ])
            ->route('AMASAMAN', '4602', [
                self::c('900000000007', 'ACTB', 'REGULAR', 100, 1000, 0, 0),
                self::c('900000000008', 'SUSP', null, 500, 4000, 0, 4000),
                self::c('900000000009', 'ACTB', 'REVERSED', 501, 5000, 1000, 0),
                self::c('900000000010', 'DISC', 'REGULAR', 1000, 7777, 3333, 0, '651'),
                self::c('900000000011', 'ACTB', 'REGULAR', 10, 100, 0, 0, '621'),
            ])
            ->route('SOWUTUOM', '4601', [self::c('910000000001', 'ACTB', 'REGULAR', 10, 100, 700, 0)])
            ->route('ODORKOR', '2202', [self::c('920000000001', '', 'REGULAR', 0.5, 10, 0, 0)]), $rcom);

        return $rcom;
    }

    private function row(array $rows, string $key): array
    {
        $row = collect($rows)->firstWhere('key', $key);
        $this->assertNotNull($row, 'row '.$key);

        return $row;
    }

    // ------------------------------------------------------------------ reconciliation

    public function test_every_table_adds_up_to_the_same_customers_and_the_route_facts(): void
    {
        $rcom = $this->publishSample();

        foreach (['private' => [11, 1092000, 455000, 872000, 867000], 'mda' => [1, 10000, 0, 10000, 10000], 'all' => [12, 1102000, 455000, 882000, 877000]] as $segment => [$accounts, $billing, $collection, $arrears, $closing]) {
            $b = $this->service()->build($rcom, '2026-07', $segment);
            $total = $b['statuses']['total'];

            $this->assertSame([$accounts, $billing, $collection, $arrears, $closing], [$total['accounts'], $total['billing'], $total['collection'], $total['arrears'], $total['closing']], $segment);
            $this->assertSame($total['arrears'] - $total['credit'], $total['closing'], 'Total Arrears minus the credits is the closing balance');
            $this->assertGreaterThanOrEqual($total['closing'], $total['arrears']);

            foreach (['statuses', 'bills'] as $table) {
                foreach (['accounts', 'billing', 'collection', 'arrears', 'closing'] as $column) {
                    $this->assertSame($total[$column], array_sum(array_column($b[$table]['rows'], $column)), $segment.' '.$table.' '.$column);
                }
            }

            $this->assertSame($accounts, array_sum(array_column($b['bands']['rows'], 'accounts')));
            $this->assertSame($accounts, $b['bands']['total']['accounts']);

            // The route facts (written at upload) agree with the customer rows read here.
            $all = $b['routes']['all_total'];
            $this->assertSame([$accounts, $billing, $collection, $arrears, $closing], [$all['accounts'], $all['billing'], $all['collection'], $all['arrears'], $all['closing']], $segment.' facts');
        }
    }

    // ------------------------------------------------------------------ A. account status

    public function test_account_status_rows_other_row_and_disconnected_tag(): void
    {
        $b = $this->service()->build($this->publishSample(), '2026-07', 'private')['statuses'];

        $this->assertSame(['ACTB', 'DISO', 'DISC', 'DISN', 'SUSP', 'other'], array_column($b['rows'], 'key'), 'Total Arrears high to low, then the code; Other last');
        $this->assertSame('Active, billing (ACTB)', $b['rows'][0]['label']);
        $this->assertSame(795000, $b['rows'][0]['arrears']);
        $this->assertSame(5, $b['rows'][0]['accounts']);

        $this->assertTrue($this->row($b['rows'], 'DISC')['disconnected']);
        $this->assertTrue($this->row($b['rows'], 'DISN')['disconnected']);
        $this->assertFalse($this->row($b['rows'], 'DISO')['disconnected'], 'DISO is not disconnected');
        $this->assertFalse($this->row($b['rows'], 'SUSP')['disconnected']);

        $disn = $this->row($b['rows'], 'DISN');
        $this->assertSame([0, -5000, 15000], [$disn['arrears'], $disn['closing'], $disn['collection']]);

        // The unknown status (ACTIVE) and the blank one fold into Other.
        $other = $this->row($b['rows'], 'other');
        $this->assertSame(BreakdownService::OTHER_STATUS_LABEL, $other['label']);
        $this->assertSame([2, 41000, 40000, 1000], [$other['accounts'], $other['billing'], $other['collection'], $other['arrears']]);

        $this->assertSame(26000, $b['disconnected_arrears']);
        $this->assertSame(3.0, $b['disconnected_share']);
        $this->assertSame('Accounts that are disconnected (DISC, DISN) hold GH¢ 260, 3.0% of the Total Arrears.', $b['sentence']);
        $this->assertSame('GH¢ 8.0K', $b['chart']['value_labels'][0]);
        $this->assertSame(7950.0, (float) $b['chart']['values'][0]);
    }

    // ------------------------------------------------------------------ B. bill status

    public function test_bill_status_rows_estimates_unbilled_and_the_doughnut(): void
    {
        $rcom = $this->publishSample();
        $b = $this->service()->build($rcom, '2026-07', 'private')['bills'];

        $this->assertSame(['REGULAR', 'ESTIMATED', 'ESTIMATE', 'UNBILLED', 'other'], array_column($b['rows'], 'key'));
        $this->assertSame(Vocabulary::ESTIMATES['ESTIMATED']['label'], $this->row($b['rows'], 'ESTIMATED')['label']);
        $this->assertSame(Vocabulary::ESTIMATES['ESTIMATE']['info'], $this->row($b['rows'], 'ESTIMATE')['info']);
        $this->assertSame([6, 196000], [$this->row($b['rows'], 'REGULAR')['accounts'], $this->row($b['rows'], 'REGULAR')['arrears']]);
        $this->assertSame([2, 600000], [$this->row($b['rows'], 'other')['accounts'], $this->row($b['rows'], 'other')['arrears']], 'blank and REVERSED are Other');

        $this->assertSame(2, $b['estimated_accounts']);
        $this->assertSame(18.2, $b['estimated_share']);
        $this->assertSame(50000, $b['unbilled_arrears']);
        $this->assertSame(Vocabulary::ESTIMATED_LABEL.': 2 accounts (18.2% of accounts). GH¢ 500 of the Total Arrears sits on unbilled accounts.', $b['sentence']);

        // Shares rounded by largest remainder: they add up to exactly 100.0.
        $this->assertSame(['54.5%', '9.1%', '9.1%', '9.1%', '18.2%'], $b['chart']['texts']);
        $this->assertSame('11', $b['chart']['center']);

        // Government has one REGULAR account: the empty slices are dropped, the table keeps every status.
        $mda = $this->service()->build($rcom, '2026-07', 'mda')['bills'];
        $this->assertSame([Vocabulary::BILL_STATUS_LABELS['REGULAR']], $mda['chart']['labels']);
        $this->assertSame(['100.0%'], $mda['chart']['texts']);
        $this->assertCount(4, $mda['rows']);
    }

    // ------------------------------------------------------------------ C. consumption bands

    public function test_consumption_bands_edges_shares_and_averages(): void
    {
        $b = $this->service()->build($this->publishSample(), '2026-07', 'private')['bands'];

        // Lower edge excluded, upper included: 5 is "up to 5", 5.5 and 10 are "5 to 10", 501 is over 500.
        $this->assertSame(
            ['none' => 1, 'up_to_5' => 2, '5_10' => 3, '10_20' => 1, '20_50' => 1, '50_100' => 1, '100_500' => 1, 'over_500' => 1],
            array_combine(array_column($b['rows'], 'key'), array_column($b['rows'], 'accounts')),
        );
        $this->assertSame([0, 6000, 26000, 20000, 40000, 100000, 400000, 500000], array_column($b['rows'], 'charge'));
        $this->assertSame(1092000, $b['total']['charge']);

        $this->assertEqualsWithDelta(100.0, array_sum(array_column($b['rows'], 'accounts_share')), 0.0001);
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($b['rows'], 'charge_share')), 0.0001);
        $this->assertSame(45.8, $this->row($b['rows'], 'over_500')['charge_share']);
        $this->assertSame(8667, $this->row($b['rows'], '5_10')['average'], 'GH¢ 260 / 3, to the pesewa');
        $this->assertSame(0.0, $this->row($b['rows'], 'none')['charge_share']);
        $this->assertSame(0, $b['no_charge_accounts']);
        $this->assertNull($b['no_charge_sentence']);
        $this->assertSame('1 account using over 500 m³ makes up 45.8% of the water charge.', $b['sentence']);
        $this->assertSame(['1', '2', '3', '1', '1', '1', '1', '1'], $b['chart']['value_labels']);
    }

    public function test_a_missing_water_charge_is_counted_but_left_out_of_the_charge(): void
    {
        $rcom = $this->publishSample();
        DB::table('com_customer_months')->where('account_no', '900000000002')->update(['water_charge' => null]);
        Cache::flush();

        $b = $this->service()->build($rcom, '2026-07', 'private')['bands'];
        $band = $this->row($b['rows'], 'up_to_5');

        $this->assertSame([2, 1000, 1, 1000], [$band['accounts'], $band['charge'], $band['charged'], $band['average']]);
        $this->assertSame(1, $b['no_charge_accounts']);
        $this->assertStringStartsWith('1 account has no water charge recorded', $b['no_charge_sentence']);
    }

    public function test_shares_are_null_on_a_zero_whole(): void
    {
        $this->assertSame([null, null], $this->service()->shares([0, 0], 0));
        $this->assertSame([33.4, 33.3, 33.3], $this->service()->shares([1, 1, 1], 3));
    }

    // ------------------------------------------------------------------ D. top routes

    public function test_routes_are_district_and_code_ranked_by_total_arrears(): void
    {
        $r = $this->service()->build($this->publishSample(), '2026-07', 'private')['routes'];

        $this->assertSame(['Amasaman District 4602', 'Amasaman District 4601', 'Sowutuom 4601', 'Odorkor 2202'], array_column($r['rows'], 'label'), 'the same code in two districts stays apart');
        $this->assertSame([700000, 91000, 80000, 1000], array_column($r['rows'], 'arrears'));
        $this->assertSame(4, $r['route_count']);
        $this->assertSame(100.0, $r['top_share']);
        $this->assertSame(['GH¢ 7.0K', 'GH¢ 910', 'GH¢ 800', 'GH¢ 10'], $r['chart']['value_labels']);
    }

    public function test_only_the_top_ten_routes_are_listed_with_the_totals_of_all(): void
    {
        $rcom = $this->rcom();
        $book = BillingWorkbook::make()->period('July-2026 - July-2026');

        // Twelve Odorkor routes owing GH¢ 10..120; 2301 and 2302 both owe GH¢ 120 (tie: by label).
        foreach (range(1, 12) as $i) {
            $code = (string) (2300 + $i);
            $book->route('ODORKOR', $code, [self::c('93000000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'ACTB', 'REGULAR', 1, 10, $i === 1 ? 110 : $i * 10 - 10, 0)]);
        }

        $this->publishMonth($book, $rcom);
        $r = $this->service()->build($rcom, '2026-07', 'private')['routes'];

        $this->assertCount(10, $r['rows']);
        $this->assertSame(['Odorkor 2301', 'Odorkor 2312', 'Odorkor 2311'], array_slice(array_column($r['rows'], 'label'), 0, 3));
        $this->assertSame(12, $r['route_count']);
        // All: 120 + (20 + 30 + ... + 120) = 120 + 770 = 890; the top 10 leave out 20 and 30.
        $this->assertSame(89000, $r['all_total']['arrears']);
        $this->assertSame(84000, $r['top_total']['arrears']);
        $this->assertSame(94.4, $r['top_share']);
    }

    // ------------------------------------------------------------------ scope, switch and permissions

    public function test_a_district_user_reads_only_their_district(): void
    {
        $this->publishSample();
        $manager = $this->districtManager('DM001', $this->amasaman);
        $b = $this->service()->build($manager, '2026-07', 'private');

        $this->assertSame(9, $b['statuses']['total']['accounts']);
        $this->assertSame(['Amasaman District 4602', 'Amasaman District 4601'], array_column($b['routes']['rows'], 'label'));

        Livewire::actingAs($manager)->withQueryParams(['tab' => 'breakdown', 'district' => $this->sowutuom->id])->test(Overview::class)->assertNotFound();
        Livewire::actingAs($this->rcom('RC002'))->withQueryParams(['tab' => 'breakdown', 'district' => $this->kumasi->id])->test(Overview::class)->assertNotFound();
        Livewire::actingAs($this->rcom('RC003'))->withQueryParams(['tab' => 'breakdown', 'district' => $this->amasaman->id])->test(Overview::class)
            ->assertOk()->assertViewHas('breakdown', fn ($b) => $b['district_id'] === $this->amasaman->id && $b['statuses']['total']['accounts'] === 9);
    }

    public function test_without_view_customers_there_is_no_tab_and_no_export(): void
    {
        $this->publishSample();
        $viewer = $this->holder('VW001', $this->regionalOffice, ['commercial.view', 'commercial.export']);

        Livewire::actingAs($viewer)->test(Overview::class)->assertOk()->assertDontSee('tab=breakdown');
        Livewire::actingAs($viewer)->withQueryParams(['tab' => 'breakdown'])->test(Overview::class)->assertForbidden();
        $this->actingAs($viewer)->get(route('commercial.export', ['report' => 'balances', 'format' => 'xlsx', 'month' => '2026-07']))->assertForbidden();
        $this->assertSame(0, AuditLog::query()->where('action', 'like', 'commercial.export_balances%')->count());

        // view_customers but no export: the tab, but no download.
        $manager = $this->districtManager('DM002', $this->amasaman);
        Livewire::actingAs($manager)->test(Overview::class)->assertSee('tab=breakdown');
        $this->actingAs($manager)->get(route('commercial.export', ['report' => 'balances', 'format' => 'pdf', 'month' => '2026-07']))->assertForbidden();
    }

    public function test_a_not_counted_account_appears_nowhere_and_others_falls_back_to_private(): void
    {
        $rcom = $this->publishSample();

        foreach (['private', 'mda', 'all', 'others'] as $segment) {
            $b = $this->service()->build($rcom, '2026-07', $segment);
            $json = json_encode($b);
            $this->assertStringNotContainsString('1111000', $json, $segment);
            $this->assertStringNotContainsString('777700', $json, $segment.': no Not counted charge');
        }

        $this->assertSame('private', $this->service()->build($rcom, '2026-07', 'others')['segment']);
        $this->assertSame(1, $this->service()->build($rcom, '2026-07', 'mda')['statuses']['total']['accounts']);
    }

    // ------------------------------------------------------------------ the screen

    public function test_the_screen_shows_the_four_tables_tooltips_and_value_labels_but_no_customer(): void
    {
        $rcom = $this->publishSample();

        $component = Livewire::actingAs($rcom)->withQueryParams(['tab' => 'breakdown'])->test(Overview::class)->assertOk()
            ->assertViewHas('tab', 'breakdown')
            ->assertSee('Active, billing (ACTB)')
            ->assertSee(BreakdownService::OTHER_STATUS_LABEL)
            ->assertSee(Vocabulary::TOTAL_ARREARS_INFO)
            ->assertSee(Vocabulary::CLOSING_BALANCE_INFO)
            ->assertSee(Vocabulary::ESTIMATES['ESTIMATE']['info'])
            ->assertSee('Amasaman District 4602')
            ->assertSee('8.0K', false)
            ->assertSee('export/balances/xlsx', false)->assertSee('export/balances/pdf', false)
            ->assertDontSee('900000000002')
            ->assertDontSee('Customer 9000');

        $html = $component->html();
        $this->assertSame(4, substr_count($html, 'has-value-labels'), 'every chart prints its values');
    }

    // ------------------------------------------------------------------ the exports

    public function test_the_excel_has_the_four_sheets_and_one_audit_row_of_counts(): void
    {
        Excel::fake();
        $rcom = $this->publishSample();

        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'balances', 'format' => 'xlsx', 'month' => '2026-07']))->assertOk();

        Excel::assertDownloaded('commercial_balances_accra-west_2026-07_private.xlsx', function (TitledReportExport $export) {
            $sheets = $export->sheets();
            $this->assertSame(['Account status', 'Bill status', 'Consumption bands', 'Top 10 routes'], array_map(fn ($sheet) => $sheet->title(), array_slice($sheets, 1)));
            $this->assertContains(Vocabulary::TOTAL_ARREARS.' (GH¢)', $sheets[1]->headings());
            $first = $sheets[1]->array()[0];
            $this->assertSame('Active, billing (ACTB)', $first[0]);
            $this->assertSame(7950.0, $first[6]);
            $all = json_encode(array_map(fn ($sheet) => [$sheet->headings(), $sheet->array()], $sheets));
            $this->assertStringNotContainsString('Customer 9', $all);
            $this->assertStringNotContainsString('900000000', $all);

            return true;
        });

        $audit = AuditLog::query()->where('action', 'commercial.export_balances_xlsx')->sole();
        $this->assertSame(['statuses' => 6, 'bills' => 5, 'bands' => 8, 'routes' => 4], $audit->metadata['rows']);
        $json = json_encode($audit->toArray());
        $this->assertStringNotContainsString('Amasaman', $json);
        $this->assertStringNotContainsString('872000', $json);
        $this->assertStringNotContainsString('8720', $json);

        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'balances', 'format' => 'xlsx', 'month' => '2026-07', 'district' => $this->kumasi->id]))->assertNotFound();
    }

    public function test_the_pdf_prints_the_same_strings_as_the_screen(): void
    {
        $rcom = $this->publishSample();

        $response = $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'balances', 'format' => 'pdf', 'month' => '2026-07', 'district' => $this->amasaman->id]));
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertSame(1, AuditLog::query()->where('action', 'commercial.export_balances_pdf')->count());

        $b = $this->service()->build($rcom, '2026-07', 'private');
        $layout = app(CommercialExportService::class)->balancesPdf($b, now());
        $html = view('exports.commercial-balances-pdf', ['report' => $layout])->render();
        $svg = fn (?string $uri) => base64_decode(substr((string) $uri, strpos((string) $uri, ',') + 1));

        $this->assertStringContainsString(e($b['statuses']['sentence']), $html);
        $this->assertStringContainsString(e(Vocabulary::TOTAL_ARREARS_INFO), $html);

        foreach ($b['statuses']['chart']['value_labels'] as $text) {
            $this->assertStringContainsString(htmlspecialchars($text, ENT_XML1), $svg($layout['sections'][0]['svg']));
        }

        foreach ($b['bills']['chart']['texts'] as $text) {
            $this->assertStringContainsString($text, $svg($layout['sections'][1]['svg']));
        }

        foreach ($b['bands']['chart']['value_labels'] as $text) {
            $this->assertStringContainsString('>'.$text.'<', $svg($layout['sections'][2]['svg']));
        }

        foreach ($b['routes']['chart']['value_labels'] as $text) {
            $this->assertStringContainsString(htmlspecialchars($text, ENT_XML1), $svg($layout['sections'][3]['svg']));
        }

        $this->assertSame(Format::money1(795000), 'GH¢ 8.0K');
    }

    // ------------------------------------------------------------------ the wording

    /** "Owed" is gone from every heading of a total; only the per-account columns keep it (the Debtors and Customer growth lists). */
    public function test_owed_is_only_left_on_the_per_account_columns(): void
    {
        $allowed = [
            'resources/views/livewire/commercial/customer-growth.blade.php' => 1,
            'resources/views/livewire/commercial/debtors.blade.php' => 2,
            'app/Services/Commercial/CommercialExportService.php' => 4,
        ];
        $files = array_merge(
            glob(base_path('resources/views/livewire/commercial/*.blade.php')),
            glob(base_path('resources/views/livewire/commercial/partials/*.blade.php')),
            glob(base_path('resources/views/exports/commercial-*.blade.php')),
            [base_path('app/Services/Commercial/CommercialExportService.php'), base_path('app/Services/Commercial/DashboardService.php'), base_path('app/Services/Commercial/InsightService.php'), base_path('app/Services/Commercial/BreakdownService.php')],
        );

        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file, strlen(base_path()) + 1));
            $lines = preg_grep('/\bOwed\b|>Arrears \(GH|\'Arrears \(GH/', array_filter(explode("\n", file_get_contents($file)), fn ($line) => ! preg_match('/^\s*(\*|\/\/|\{\{--)/', $line)));
            $this->assertSame($allowed[$relative] ?? 0, count($lines), $relative.': '.implode(' | ', $lines));
        }
    }
}
