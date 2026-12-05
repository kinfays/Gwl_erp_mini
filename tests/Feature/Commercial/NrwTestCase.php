<?php

namespace Tests\Feature\Commercial;

use App\Models\District;
use App\Models\DistSivReading;
use App\Models\User;
use App\Services\Commercial\NrwService;
use App\Services\Distribution\SivService;
use Database\Seeders\DistributionRolePermissionSeeder;
use DateTimeImmutable;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * Fixtures for the NRW tests (docs/23-module-commercial.md section 13): the Commercial ones (Accra West with Amasaman,
 * Darkuman/ Gbawe, Sowutuom, Odorkor, Head Office and the regional office; clock 28 Nov 2026) plus the Distribution grants,
 * a Distribution Officer and helpers that record SIV through SivService.
 *
 * The billing month used by most tests (nrwMonth()), by hand:
 *  - Amasaman 4601: two Private customers (611) and one Government (620), 10 m3 and GH¢ 108 each: All = 30 m3 / GH¢ 324,
 *    Private only = 20 m3.
 *  - Darkuman (file name DARKUMAN/GBAWE): one MDA customer (620), 40 m3, GH¢ 408, bill ESTIMATED.
 *  - Sowutuom 4601: one Private customer, 20 m3, GH¢ 208.
 *  - Odorkor 2202: one Private customer, 10 m3, GH¢ 108.
 */
abstract class NrwTestCase extends CommercialTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DistributionRolePermissionSeeder::class);
    }

    protected function nrw(): NrwService
    {
        return app(NrwService::class);
    }

    /** A Distribution Officer of Accra West (regional office). */
    protected function distOfficer(string $staffId = 'DO001'): User
    {
        return $this->person($staffId, $this->regionalOffice, ['employee', 'distribution_officer']);
    }

    /** Records one month of SIV through SivService; $initial only counts for the district's first reading. */
    protected function recordSiv(District $district, string $month, string $final, ?string $initial = null): DistSivReading
    {
        return app(SivService::class)->record($this->distOfficer(), $district->id, [
            'period_month' => $month,
            'initial_volume' => $initial,
            'final_volume' => $final,
        ]);
    }

    protected function nrwMonth(string $period = 'July-2026 - July-2026'): BillingWorkbook
    {
        $month = DateTimeImmutable::createFromFormat('!F-Y', explode(' - ', $period)[0]);
        $bill = $month->format('M-Y');

        return BillingWorkbook::make()->period($period)
            ->route('AMASAMAN', '4601', [
                BillingWorkbook::customer('100000000001', ['bill_month' => $bill]),
                BillingWorkbook::customer('100000000002', ['bill_month' => $bill]),
                BillingWorkbook::customer('100000000003', ['service_category' => '620', 'account_name' => 'Government Office', 'bill_month' => $bill]),
            ])
            ->route('DARKUMAN/GBAWE', '5101', [
                BillingWorkbook::customer('400000000001', ['service_category' => '620', 'consume' => 40, 'water_charge' => 400, 'bill_status' => 'ESTIMATED', 'bill_month' => $bill]),
            ])
            ->route('SOWUTUOM', '4601', [
                BillingWorkbook::customer('200000000001', ['consume' => 20, 'water_charge' => 200, 'bill_month' => $bill]),
            ])
            ->route('ODORKOR', '2202', [
                BillingWorkbook::customer('300000000001', ['bill_month' => $bill]),
            ]);
    }

    /** The report row of a district (by id) in a report. */
    protected function rowOf(array $report, District $district): array
    {
        return collect($report['rows'])->firstWhere('district_id', $district->id) ?? $this->fail('No row for '.$district->district_name);
    }
}
