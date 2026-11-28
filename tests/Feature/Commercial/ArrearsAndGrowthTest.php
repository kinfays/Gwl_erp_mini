<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\CustomerGrowth;
use App\Livewire\Commercial\Debtors;
use App\Models\AuditLog;
use App\Services\Commercial\ArrearsAgeService;
use App\Services\Commercial\CustomerGrowthService;
use App\Services\Commercial\Period;
use App\Services\Commercial\Vocabulary;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;
use Tests\Support\Commercial\BillingWorkbook;

class ArrearsAndGrowthTest extends CommercialTestCase
{
    private function arrears(): ArrearsAgeService
    {
        return app(ArrearsAgeService::class);
    }

    private function growth(): CustomerGrowthService
    {
        return app(CustomerGrowthService::class);
    }

    /** A month of Amasaman (route 4601) and Odorkor (2202) with the given customers: account => overrides. */
    private function month(string $name, array $amasaman, array $odorkor = ['300000000001' => []]): BillingWorkbook
    {
        $build = fn (array $set) => array_map(fn ($account) => BillingWorkbook::customer((string) $account, $set[$account]), array_keys($set));

        return BillingWorkbook::make()->period($name.'-2026 - '.$name.'-2026')
            ->route('AMASAMAN', '4601', $build($amasaman))
            ->route('ODORKOR', '2202', $build($odorkor));
    }

    public function test_the_age_definitions(): void
    {
        $july = Period::fromKey('2026-07');

        $this->assertSame(16, $this->arrears()->daysSincePayment('2026-07-15', $july), 'counted to the end of the bill month');
        $this->assertSame(0, $this->arrears()->daysSincePayment('2026-08-03', $july), 'a payment after the month end is 0 days');
        $this->assertNull($this->arrears()->daysSincePayment(null, $july), 'no payment date = never');

        $this->assertSame('within_30', $this->arrears()->band(30));
        $this->assertSame('31_60', $this->arrears()->band(31));
        $this->assertSame('61_90', $this->arrears()->band(90));
        $this->assertSame('91_180', $this->arrears()->band(152));
        $this->assertSame('over_180', $this->arrears()->band(181));
        $this->assertSame('never', $this->arrears()->band(null));

        $this->assertSame(2.5, $this->arrears()->monthsOwed(27000, 10800));
        $this->assertNull($this->arrears()->monthsOwed(27000, null), 'never billed: blank');
        $this->assertNull($this->arrears()->monthsOwed(-500, 10800), 'a credit owes nothing');
    }

    public function test_debtors_bands_months_owed_months_in_arrears_and_credits(): void
    {
        $rcom = $this->rcom();

        // July alone: months in arrears needs history.
        $this->publishMonth($this->month('July', [
            '100000000001' => [],
            '100000000002' => ['paid_this_month' => 0, 'last_pay_date' => null],
            '100000000003' => ['paid_this_month' => 1000],
        ]));

        $list = $this->arrears()->debtors($rcom, '2026-07', 'private', $this->amasaman->id, 'all', '', 'balance_due', 'desc', 1);
        $this->assertSame(['100000000002', '100000000001'], array_column($list['rows'], 'account_no'), 'the account in credit is not a debtor');
        $this->assertTrue($list['rows'][0]['months_in_arrears']['needs_history']);
        $this->assertSame('never', $list['rows'][0]['band']);
        $this->assertSame(1.5, $list['rows'][0]['months_owed'], 'GH¢ 158 owed / GH¢ 108 bill = 1.46');

        $summary = $this->arrears()->districtSummary($rcom, '2026-07', 'private', $this->amasaman->id);
        $amasaman = $summary['districts'][0];
        $this->assertSame(5800 + 15800, $amasaman['owed'], 'balances above zero only');
        $this->assertSame(1000 * 100 - 15800, $amasaman['credit'], 'the credit is kept apart, never netted');
        $this->assertSame(15800, $amasaman['bands']['never']);
        $this->assertSame(5800, $amasaman['bands']['within_30']);
        $this->assertSame(16.0, $amasaman['avg_days'], 'never-paid accounts are left out of the weighted average days');
    }

    public function test_months_in_arrears_counts_consecutive_uploaded_months(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('May', ['100000000001' => ['paid_this_month' => 500], '100000000002' => []]));
        $this->publishMonth($this->month('June', ['100000000001' => [], '100000000002' => []]));
        $this->publishMonth($this->month('July', ['100000000001' => ['paid_this_month' => 0, 'last_pay_date' => new DateTimeImmutable('2026-06-10')], '100000000002' => []]));

        $rows = collect($this->arrears()->debtors($rcom, '2026-07', 'private', $this->amasaman->id, 'all', '', 'account_no', 'asc', 1)['rows'])->keyBy('account_no');

        $this->assertSame(['months' => 2, 'at_least' => false, 'needs_history' => false], $rows['100000000001']['months_in_arrears'], 'in credit in May, owing June and July');
        $this->assertSame(['months' => 3, 'at_least' => true, 'needs_history' => false], $rows['100000000002']['months_in_arrears'], 'owing since the first uploaded month: 3 or more');

        $stopped = $this->arrears()->debtors($rcom, '2026-07', 'private', null, 'stopped', '', 'balance_due', 'desc', 1);
        $this->assertSame(['100000000001'], array_column($stopped['rows'], 'account_no'), 'paid in June, nothing in July');
    }

    public function test_disconnected_accounts_that_still_owe(): void
    {
        $this->publishMonth($this->month('July', ['100000000001' => ['account_status' => 'DISN'], '100000000002' => ['account_status' => 'DISC', 'paid_this_month' => 1000], '100000000003' => ['account_status' => 'ACTN']]));

        $rows = $this->arrears()->debtors($this->rcom(), '2026-07', 'all', null, 'disconnected', '', 'balance_due', 'desc', 1)['rows'];
        $this->assertSame(['100000000001'], array_column($rows, 'account_no'));
        $this->assertSame('Disconnected, non-payment (DISN)', $rows[0]['status_label']);
        $this->assertSame('Domestic metered (611)', $rows[0]['category_label']);

        foreach (['DISC', 'DISN', 'DISO', ' disc '] as $code) {
            $this->assertTrue(Vocabulary::isDisconnected($code), $code);
        }

        foreach (['ACTB', 'ACTN', 'SUSP', 'HOLD', 'NFLO', 'VACN', 'TRFR', 'CNTL', '', null] as $code) {
            $this->assertFalse(Vocabulary::isDisconnected($code), (string) $code);
        }

        $this->assertSame('Active, billing (ACTB)', Vocabulary::statusLabel('actb'));
        $this->assertSame('Category 999', Vocabulary::categoryLabel('999'));
        $this->assertSame('Ministries, departments and agencies (621)', Vocabulary::categoryLabel('621'));
    }

    public function test_customer_rows_are_scoped_exactly_like_the_districts(): void
    {
        $this->publishMonth($this->month('July', ['100000000001' => []]));
        $manager = $this->districtManager('DM001', $this->amasaman);

        $mine = $this->arrears()->debtors($manager, '2026-07', 'all', null, 'all', '', 'balance_due', 'desc', 1)['rows'];
        $this->assertSame(['100000000001'], array_column($mine, 'account_no'));

        $searched = $this->arrears()->debtors($manager, '2026-07', 'all', null, 'all', '300000000001', 'balance_due', 'desc', 1)['rows'];
        $this->assertSame([], $searched, 'searching another district\'s account finds nothing');
        $this->assertSame([], $this->arrears()->debtors($manager, '2026-07', 'all', null, 'all', 'Customer 3000', 'balance_due', 'desc', 1)['rows'], 'nor by name');

        Livewire::actingAs($manager)->withQueryParams(['account' => '300000000001'])->test(Debtors::class)->assertNotFound();
        Livewire::actingAs($manager)->withQueryParams(['district' => $this->odorkor->id])->test(Debtors::class)->assertNotFound();

        $this->expectException(ModelNotFoundException::class);
        $this->arrears()->account($manager, '300000000001', '2026-07');
    }

    public function test_the_debtors_screen_and_its_export(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('July', ['100000000001' => [], '100000000002' => ['paid_this_month' => 0]]));

        Livewire::actingAs($rcom)->test(Debtors::class)
            ->assertSee('Debtors and age of arrears')
            ->assertSee('Customer 100000000002')
            ->assertSee('Needs more months')
            ->call('showAccount', '100000000002')
            ->assertSee('100000000002 - Customer 100000000002')
            ->call('closeAccount')
            ->set('search', '100000000001')
            ->assertDontSee('Customer 100000000002');

        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'debtors', 'format' => 'xlsx', 'month' => '2026-07']))->assertOk();
        $audit = json_encode(AuditLog::query()->where('action', 'commercial.export_debtors_xlsx')->sole()->toArray());
        $this->assertStringNotContainsString('Customer 1', $audit);
        $this->assertStringNotContainsString('100000000001', $audit);

        $viewer = $this->holder('VW001', $this->regionalOffice, ['commercial.view', 'commercial.export']);
        Livewire::actingAs($viewer)->test(Debtors::class)->assertForbidden();
        $this->actingAs($viewer)->get(route('commercial.export', ['report' => 'debtors', 'format' => 'xlsx', 'month' => '2026-07']))->assertForbidden();
    }

    public function test_new_lost_and_returned_customers(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('May', ['100000000001' => [], '100000000002' => [], '100000000003' => []]));

        $may = $this->growth()->month($rcom, '2026-05', 'private');
        $this->assertTrue($may['baseline'], 'the first upload is the baseline: no new figure');

        $this->publishMonth($this->month('June', ['100000000001' => [], '100000000002' => [], '100000000004' => ['water_charge' => 0, 'rural_water' => 0, 'fire_fighting' => 0, 'service_charge' => 0, 'paid_this_month' => 0]]));
        $this->publishMonth($this->month('July', ['100000000001' => [], '100000000003' => [], '100000000004' => [], '100000000005' => []]));

        $june = collect($this->growth()->month($rcom, '2026-06', 'private')['districts'])->firstWhere('district_id', $this->amasaman->id);
        $this->assertSame([1, 1, 0], [$june['new'], $june['lost'], $june['returned']]);
        $this->assertSame(1, $june['new_not_billed']);

        $july = $this->growth()->month($rcom, '2026-07', 'private');
        $amasaman = collect($july['districts'])->firstWhere('district_id', $this->amasaman->id);
        $this->assertSame(1, $amasaman['new'], 'only 100000000005: 100000000003 came back and is not new');
        $this->assertSame(1, $amasaman['returned']);
        $this->assertSame(1, $amasaman['lost'], '100000000002 left');
        $this->assertSame(1, $amasaman['net']);
        $this->assertSame(4, $amasaman['accounts']);

        $list = $this->growth()->newCustomers($rcom, '2026-07', 'private', $this->amasaman->id, 'year', '', 'account_no', 'asc', 1)['rows'];
        $this->assertSame(['100000000004', '100000000005'], array_column($list, 'account_no'), 'May is the baseline, so its accounts are never new');
        $this->assertSame('2026-06', $list[0]['first_month']);
        $this->assertSame(10800, $list[0]['billed'], 'billed so far: nothing in June, GH¢ 108 in July');
        $this->assertFalse($list[0]['not_yet_billed']);
    }

    public function test_a_skipped_month_and_a_replaced_upload_are_followed(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('May', ['100000000001' => []]));
        $this->publishMonth($this->month('July', ['100000000001' => [], '100000000009' => []]));

        $this->assertTrue($this->growth()->month($rcom, '2026-07', 'private')['gap'], 'June is missing: July includes the gap');

        $this->publishMonth($this->month('June', ['100000000001' => []]));
        $amasaman = fn () => collect($this->growth()->month($rcom, '2026-07', 'private')['districts'])->firstWhere('district_id', $this->amasaman->id);
        $this->assertSame(1, $amasaman()['new']);

        // June is re-uploaded with 100000000009 in it: July no longer counts it as new.
        $this->publishMonth($this->month('June', ['100000000001' => [], '100000000009' => []]));
        $this->assertSame(0, $amasaman()['new'], 'the replaced upload recomputes the next month');
    }

    public function test_growth_is_scoped_like_the_customers(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('June', ['100000000001' => []], ['300000000001' => []]));
        $this->publishMonth($this->month('July', ['100000000001' => [], '100000000002' => []], ['300000000001' => [], '300000000002' => []]));

        $manager = $this->districtManager('DM001', $this->amasaman);
        $july = $this->growth()->month($manager, '2026-07', 'private');
        $this->assertSame([$this->amasaman->id], array_column($july['districts'], 'district_id'));
        $this->assertSame(1, $july['total']['new']);
        $this->assertSame(['100000000002'], array_column($this->growth()->newCustomers($manager, '2026-07', 'private', null, 'month', '', 'account_no', 'asc', 1)['rows'], 'account_no'));

        Livewire::actingAs($manager)->test(CustomerGrowth::class)->assertSee('Customer 100000000002')->assertDontSee('Customer 300000000002');
        Livewire::actingAs($rcom)->test(CustomerGrowth::class)->assertSee('Customer 300000000002');

        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'new_customers', 'format' => 'xlsx', 'month' => '2026-07']))->assertOk();
        $this->assertStringNotContainsString('Customer 3', json_encode(AuditLog::query()->where('action', 'commercial.export_new_customers_xlsx')->sole()->toArray()));
    }
}
