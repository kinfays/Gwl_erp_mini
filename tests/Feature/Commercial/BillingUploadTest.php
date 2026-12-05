<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\Uploads;
use App\Models\AuditLog;
use App\Models\ComCustomerMonth;
use App\Models\ComRouteFact;
use App\Models\ComUpload;
use App\Services\Commercial\CategoryGroups;
use App\Services\Commercial\Volume;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Commercial\BillingWorkbook;

class BillingUploadTest extends CommercialTestCase
{
    public function test_a_month_is_read_by_header_name_checked_and_stored_with_its_customers(): void
    {
        $rcom = $this->rcom();
        $upload = $this->upload($rcom, $this->sampleMonth());

        $this->assertSame(ComUpload::PENDING, $upload->status);
        $this->assertSame(0, $upload->blocker_count, json_encode($upload->checks));
        $this->assertSame('2026-07', $upload->period_month->format('Y-m'));
        $this->assertSame(5, $upload->customer_count);
        $this->assertSame(3, $upload->route_count);
        $this->assertSame(3, $upload->district_count);
        $this->assertNull($upload->stored_path, 'the staged file is deleted once read');
        $this->assertSame([], Storage::disk('local')->files('com-uploads'));

        $row = ComCustomerMonth::query()->where('account_no', '100000000001')->sole();
        $this->assertSame('Customer 100000000001', $row->account_name, 'account names are stored: the module shows who owes');
        $this->assertSame($this->amasaman->id, (int) $row->district_id);
        $this->assertSame('4601', $row->route_code);
        $this->assertSame('611', $row->service_category);
        $this->assertSame('private', CategoryGroups::segmentOf($row->service_category), 'the group is looked up, never stored on the customer row');
        $this->assertSame(10800, (int) $row->month_total, 'pesewas');
        $this->assertSame('10.000', Volume::normalise($row->consume));
        $this->assertSame('2026-07-15', substr((string) $row->last_pay_date, 0, 10));
        $this->assertSame('others', CategoryGroups::segmentOf(ComCustomerMonth::query()->where('account_no', '100000000003')->value('service_category')), '651 Reconnection Fee is Not counted');
        $this->assertSame(1, ComCustomerMonth::query()->where('account_no', '100000000003')->count(), 'a Not counted customer is kept in the data');
        $this->assertStringContainsString('Reconnection Fee (651) (1 customer)', implode(' ', $upload->checks['warnings']), 'the uploader is told, customers only');
        $this->assertSame(4, $upload->preview['totals']['counted']['accounts'], 'the preview counts Private + Government');
        $this->assertSame(5, $upload->preview['totals']['accounts'], 'the file\'s own totals keep every row');

        $this->assertSame(0, $this->scope()->routeFacts($rcom)->count(), 'nothing counts until it is published');
        $this->assertSame(0, $this->scope()->customers($rcom)->count());

        $this->uploads()->publish($rcom, $upload->id);

        $this->assertSame(3, $this->scope()->routeFacts($rcom)->count(), 'Amasaman, Sowutuom, Odorkor (Private): the Not counted fact is never read');
        $this->assertSame(4, ComRouteFact::query()->where('upload_id', $upload->id)->count(), 'but it is kept');
        $this->assertSame(4, $this->scope()->customers($rcom)->count(), 'the Not counted customer is never read');
    }

    public function test_the_quirks_of_the_real_file_are_read(): void
    {
        $customers = [];

        for ($i = 1; $i <= 1001; $i++) {
            $customers[] = BillingWorkbook::customer(sprintf('4%011d', $i));
        }

        $customers[] = BillingWorkbook::customer('1234567890123', ['account_name' => 'Thirteen digits']);
        $customers[] = BillingWorkbook::customer('500000000001', ['last_pay_date' => new DateTimeImmutable('1900-01-01'), 'last_read_date' => new DateTimeImmutable('2000-01-01'), 'bill_status' => 'ESTIMATE', 'meter_status' => 'F']);
        $customers[] = BillingWorkbook::customer('500000000002', ['bill_status' => 'Estimated', 'meter_status' => '', 'paid_this_month' => 500]);
        $customers[] = BillingWorkbook::customer('500000000003', ['bill_status' => 'UNBILLED', 'water_charge' => 0, 'rural_water' => 0, 'fire_fighting' => 0, 'service_charge' => 0, 'account_status' => 'DISC']);

        $workbook = BillingWorkbook::make()->route('AMASAMAN', '4601', $customers)->withGrandTotal();
        $upload = $this->publishMonth($workbook);

        $this->assertSame(1005, $upload->customer_count, 'the subtotal "Customer Count: 1,005" has a thousands comma');
        $this->assertSame('Thirteen digits', ComCustomerMonth::query()->where('account_no', '1234567890123')->value('account_name'));

        $sentinel = ComCustomerMonth::query()->where('account_no', '500000000001')->sole();
        $this->assertNull($sentinel->last_pay_date, '1900-01-01 means never');
        $this->assertNull($sentinel->last_read_date, '2000-01-01 means none');
        $this->assertSame('ESTIMATE', $sentinel->bill_status, 'ESTIMATE (no meter or faulty meter) is kept apart');
        $this->assertSame('F', $sentinel->meter_status);
        $this->assertSame('ESTIMATED', ComCustomerMonth::query()->where('account_no', '500000000002')->value('bill_status'), 'ESTIMATED (system generated), any case');
        $this->assertTrue($upload->estimates_split, 'a month read now can be split');
        $this->assertSame('U', ComCustomerMonth::query()->where('account_no', '500000000002')->value('meter_status'), 'blank is unknown');

        $fact = ComRouteFact::query()->where('segment', 'private')->sole();
        $this->assertSame(1005, (int) $fact->accounts);
        $this->assertSame(1004, (int) $fact->billed_accounts);
        $this->assertSame(2, (int) $fact->estimated_count, 'billed on an estimate: both together');
        $this->assertSame(1, (int) $fact->estimated_faulty_count);
        $this->assertSame(1, (int) $fact->estimate_no_meter_count);
        $this->assertSame(1, (int) $fact->estimate_system_count);
        $this->assertSame(10800, (int) $fact->estimate_no_meter_billing);
        $this->assertSame(10800, (int) $fact->estimate_system_billing);
        $this->assertSame(21600, (int) $fact->estimated_billing);
        $this->assertSame(0, (int) $fact->unbilled_billing, 'the unbilled account was billed nothing');
        $this->assertSame(1, (int) $fact->unbilled_count);
        $this->assertSame(1, (int) $fact->disconnected_count);
        // 500000000002 paid 500 against 50 + 108 (credit 342), the unbilled one paid 100 against 50 (credit 50): credits are
        // kept apart, never netted off the arrears of the 1,003 others (58 each).
        $this->assertSame(39200, (int) $fact->credit_balance);
        $this->assertSame(1003, (int) $fact->owing_accounts);
        $this->assertSame(1003 * 5800, (int) $fact->owed_balance);
    }

    public function test_every_refusal_blocks_the_file_and_keeps_nothing(): void
    {
        $cases = [
            'multi-month' => [BillingWorkbook::make()->period('June-2026 - July-2026')->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001')]), 'more than one month'],
            'future' => [BillingWorkbook::make()->period('December-2026 - December-2026')->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001')]), 'in the future'],
            'wrong region' => [BillingWorkbook::make()->region('ASHANTI')->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001')]), 'not for the region you upload for'],
            'unknown region' => [BillingWorkbook::make()->region('VOLTA')->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001')]), 'does not match a region'],
            'unmapped district' => [BillingWorkbook::make()->route('NOWHERE', '4601', [BillingWorkbook::customer('100000000001')]), 'does not match any district'],
            'subtotal count' => [BillingWorkbook::make()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001')], ['count' => 2]), 'says 2 customers'],
            'subtotal amount' => [BillingWorkbook::make()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001')], ['month_total' => 108.5]), 'does not equal the sum'],
            'duplicate account' => [BillingWorkbook::make()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001'), BillingWorkbook::customer('100000000001')]), 'already appears on row'],
            'month total' => [BillingWorkbook::make()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001', ['month_total' => 150])]), 'not the sum of the charge columns'],
            'formula' => [BillingWorkbook::make()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001', ['rate' => '=1+1'])]), 'holds a formula'],
            'no subtotal' => [BillingWorkbook::make()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001')], ['omit' => true]), 'no "Customer Count" subtotal row'],
            'blank name' => [BillingWorkbook::make()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001', ['account_name' => ''])]), 'account name is blank'],
        ];

        $rcom = $this->rcom();

        foreach ($cases as $name => [$workbook, $expected]) {
            $upload = $this->upload($rcom, $workbook);

            $this->assertSame(ComUpload::PENDING, $upload->status, $name);
            $this->assertGreaterThan(0, $upload->blocker_count, $name);
            $messages = collect($upload->checks['blockers'])->pluck('message')->implode(' | ');
            $this->assertStringContainsString($expected, $messages, $name);
            $this->assertStringNotContainsString('100000000001', json_encode($upload->checks), $name.': problems never hold an account number');
            $this->assertStringNotContainsString('Customer 1000', json_encode($upload->checks), $name.': nor a name');
            $this->assertSame(0, ComCustomerMonth::query()->where('upload_id', $upload->id)->count(), $name);
            $this->assertSame(0, ComRouteFact::query()->where('upload_id', $upload->id)->count(), $name);

            try {
                $this->uploads()->publish($rcom, $upload->id);
                $this->fail($name.' must not publish');
            } catch (ValidationException) {
                $this->assertSame(ComUpload::PENDING, $upload->fresh()->status);
            }
        }

        $mismatch = collect(ComUpload::query()->get())->first(fn (ComUpload $u) => str_contains(json_encode($u->checks), 'does not equal the sum'));
        $problem = collect($mismatch->checks['blockers'])->first();
        $this->assertSame('AMASAMAN 4601', $problem['route'], 'route, field, expected and found are listed');
        $this->assertSame('Month Total', $problem['field']);
        $this->assertSame('108.50', $problem['expected']);
        $this->assertSame('108.00', $problem['found']);
    }

    public function test_reupload_replaces_the_live_month_and_the_live_key_is_unique(): void
    {
        $rcom = $this->rcom();
        $path = $this->sampleMonth()->write(tempnam(sys_get_temp_dir(), 'com').'.xlsx');
        $first = $this->uploadPath($rcom, $path);
        $first = $this->uploads()->publish($rcom, $first->id)->fresh();
        $this->assertSame(ComUpload::LIVE, $first->status);

        $again = $this->uploadPath($rcom, $path);
        @unlink($path);
        $this->assertStringContainsString('same file as upload #'.$first->id, json_encode($again->checks), 'an identical file is pointed out');

        $second = $this->uploads()->publish($rcom, $again->id)->fresh();
        $first->refresh();

        $this->assertSame(ComUpload::LIVE, $second->status);
        $this->assertSame(ComUpload::VOIDED, $first->status);
        $this->assertSame('replaced', $first->void_reason);
        $this->assertSame($second->id, (int) $first->replaced_by_upload_id);
        $this->assertNull($first->live_period);
        $this->assertSame(0, ComCustomerMonth::query()->where('upload_id', $first->id)->count(), 'a replaced upload loses its customer rows');
        $this->assertSame(4, ComRouteFact::query()->where('upload_id', $first->id)->count(), 'but keeps its facts');
        $this->assertSame(1, ComUpload::query()->live()->count());
        $this->assertSame(4, $this->scope()->customers($rcom)->count(), 'only the live upload is read (and only counted customers)');

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('com_uploads')->where('id', $first->id)->update(['live_period' => DB::table('com_uploads')->where('id', $second->id)->value('live_period')]);
    }

    public function test_two_districts_with_the_same_route_code_stay_separate_routes(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth());

        $routes = $this->scope()->routeFacts($rcom)->where('route_code', '4601')->where('segment', 'private')->get();

        $this->assertSame($this->ids([$this->amasaman, $this->sowutuom]), $routes->pluck('district_id')->map(fn ($id) => (int) $id)->sort()->values()->all());
        $this->assertCount(2, $routes);
        $this->assertSame(2, (int) $routes->firstWhere('district_id', $this->amasaman->id)->accounts);
        $this->assertSame(1, (int) $routes->firstWhere('district_id', $this->sowutuom->id)->accounts);
        $this->assertSame(2, CategoryGroups::applyToCustomers(ComCustomerMonth::query()->where('route_code', '4601')->where('district_id', $this->amasaman->id), 'private')->count());
    }

    public function test_the_data_sheet_is_read_when_the_document_map_comes_first(): void
    {
        $upload = $this->upload($this->rcom(), $this->sampleMonth()->withDocumentMap());

        $this->assertSame(0, $upload->blocker_count, json_encode($upload->checks));
        $this->assertSame(5, $upload->customer_count);
        $this->assertCount(1, $upload->checks['warnings'], 'the named data sheet is read without a sheet warning');
        $this->assertStringStartsWith('These service categories in the file are not counted', $upload->checks['warnings'][0], 'only the not-counted note (651)');
    }

    public function test_a_route_repeated_in_its_own_district_is_added_together_with_a_warning(): void
    {
        $file = $this->sampleMonth()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000009')]);
        $upload = $this->upload($this->rcom(), $file);

        $this->assertSame(0, $upload->blocker_count, json_encode($upload->checks));
        $this->assertCount(2, $upload->checks['warnings'], 'the repeat, and the not-counted note (651)');
        $this->assertStringContainsString('AMASAMAN 4601 appears more than once', $upload->checks['warnings'][0]);

        $this->uploads()->publish($this->rcom(), $upload->id);
        $amasaman = ComRouteFact::query()->where('district_id', $this->amasaman->id)->where('route_code', '4601')->where('segment', 'private')->sole();
        $this->assertSame(3, (int) $amasaman->accounts, 'the two parts of Amasaman 4601 are one route');

        // Sowutuom 4601 is another district's route: never added to Amasaman's, and no warning about it.
        $sowutuom = ComRouteFact::query()->where('district_id', $this->sowutuom->id)->where('route_code', '4601')->where('segment', 'private')->sole();
        $this->assertSame(1, (int) $sowutuom->accounts);
        $this->assertSame(3, $upload->route_count, 'Amasaman 4601, Sowutuom 4601 and Odorkor 2202');
    }

    public function test_only_the_regional_office_uploads_and_only_its_own_region(): void
    {
        $file = BillingWorkbook::make()->route('KUMASI', '1001', [BillingWorkbook::customer('900000000001')]);

        foreach ([$this->officer('CO002', $this->sowutuom), $this->districtManager('DM001', $this->sowutuom), $this->holder('HO001', $this->headOffice, ['commercial.view', 'commercial.upload'])] as $user) {
            try {
                $this->upload($user, $this->sampleMonth());
                $this->fail('read-only users never upload');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        // An officer at the regional office uploads for their region, whatever region they name.
        $upload = $this->upload($this->officer(), $this->sampleMonth(), $this->ashanti->id);
        $this->assertSame($this->accraWest->id, (int) $upload->region_id);

        // super_admin must pick a region, and the file must be for it.
        try {
            $this->upload($this->superAdmin(), $file);
            $this->fail('no region picked');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('region', $e->errors());
        }

        $ashanti = $this->upload($this->superAdmin(), $file->region('ASHANTI'), $this->ashanti->id);
        $this->assertSame(0, $ashanti->blocker_count, json_encode($ashanti->checks));

        // Another region's upload is a 404 to the Accra West RCOM.
        try {
            $this->uploads()->publish($this->rcom(), $ashanti->id);
            $this->fail('another region');
        } catch (ModelNotFoundException) {
            $this->assertSame(ComUpload::PENDING, $ashanti->fresh()->status);
        }
    }

    public function test_audit_rows_hold_ids_periods_and_counts_only(): void
    {
        $rcom = $this->rcom();
        $first = $this->publishMonth($this->sampleMonth());
        $second = $this->upload($rcom, $this->sampleMonth());
        $this->uploads()->publish($rcom, $second->id);
        $this->uploads()->void($rcom, $second->id, 'Wrong export');

        $rows = AuditLog::query()->where('module', 'commercial')->get();
        $this->assertSame(['commercial.publish_upload', 'commercial.upload', 'commercial.void_upload'], $rows->pluck('action')->unique()->sort()->values()->all());
        $this->assertSame(2, $rows->where('action', 'commercial.void_upload')->count(), 'the replaced one and the withdrawn one');

        $payload = json_encode($rows->toArray());

        foreach (['100000000001', 'Customer 1', 'Others Ltd', '108', 'billing-report.xlsx', 'Wrong export'] as $secret) {
            $this->assertStringNotContainsString($secret, $payload);
        }

        $this->assertStringContainsString('"period":"2026-07"', $payload);
        $this->assertSame(ComUpload::VOIDED, $first->fresh()->status);
    }

    public function test_the_uploads_screen_and_the_http_upload(): void
    {
        $rcom = $this->rcom();
        $path = tempnam(sys_get_temp_dir(), 'com').'.xlsx';
        $this->sampleMonth()->write($path);

        $response = $this->actingAs($rcom)->post(route('commercial.uploads.store'), ['file' => new UploadedFile($path, 'july.xlsx', null, null, true)]);
        @unlink($path);

        $upload = ComUpload::query()->sole();
        $response->assertRedirect(route('commercial.uploads', ['upload' => $upload->id]));

        Livewire::actingAs($rcom)->withQueryParams(['upload' => $upload->id])->test(Uploads::class)
            ->assertSee('Every route adds up')
            ->assertSee('Amasaman District')
            ->assertSee('Publish July 2026')
            ->call('publish', $upload->id)
            ->assertHasNoErrors()
            ->assertSee('Live');

        $this->assertTrue($upload->fresh()->isLive());

        $this->actingAs($rcom)->post(route('commercial.uploads.store'), ['file' => UploadedFile::fake()->create('notes.pdf', 10)])
            ->assertRedirect(route('commercial.uploads'))
            ->assertSessionHasErrors('file');

        Livewire::actingAs($this->officer('CO002', $this->sowutuom))->test(Uploads::class)->assertForbidden();
        $this->actingAs($this->districtManager('DM001', $this->sowutuom))->get(route('commercial.uploads'))->assertForbidden();
    }
}
