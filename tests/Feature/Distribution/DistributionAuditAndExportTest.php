<?php

namespace Tests\Feature\Distribution;

use App\Exports\Shared\TitledReportExport;
use App\Models\AuditLog;
use App\Models\District;
use App\Models\Region;
use Maatwebsite\Excel\Facades\Excel;

class DistributionAuditAndExportTest extends DistributionTestCase
{
    public function test_every_write_leaves_an_audit_row_with_ids_district_period_and_fields_only(): void
    {
        $officer = $this->officer();
        [, , , $october] = $this->recordAmasaman($officer);
        $this->siv()->update($officer, $october->id, ['final_volume' => '3,936,600'], 1);
        $this->siv()->void($officer, $october->id, 'SECRET-REASON meter misread');

        $rows = AuditLog::query()->where('module', 'distribution')->get();
        $actions = $rows->pluck('action')->countBy()->all();

        $this->assertSame(['distribution.record_siv' => 4, 'distribution.update_siv' => 1, 'distribution.void_siv' => 1], $actions);

        $update = $rows->firstWhere('action', 'distribution.update_siv');
        $this->assertSame(['district_id' => $this->amasaman->id, 'period' => '2026-10', 'fields' => ['final_volume']], $update->new_values);
        $this->assertSame($october->id, $update->target_id);

        $void = $rows->firstWhere('action', 'distribution.void_siv');
        $this->assertSame(['district_id' => $this->amasaman->id, 'period' => '2026-10'], $void->new_values);

        $everything = $rows->map(fn (AuditLog $row) => json_encode([$row->old_values, $row->new_values, $row->metadata]))->implode(' ');

        foreach (['3692194', '3747241', '3936523', '3936600', '61569', 'SECRET-REASON', 'misread', 'Amasaman'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything, "audit rows must not hold {$secret}");
        }
    }

    public function test_the_month_export_is_the_officers_region_and_unrecorded_is_not_zero(): void
    {
        Excel::fake();

        $officer = $this->officer();
        $this->recordAmasaman($officer);
        $this->recordAmasaman($this->officer('DO900', $this->kumasi), $this->kumasi);

        $this->actingAs($officer)->get(route('distribution.export.month', ['year' => 2026, 'month' => 10]))->assertOk();

        Excel::assertDownloaded('supply-input-volumes-accra-west-2026-10.xlsx', function (TitledReportExport $export): bool {
            $rows = $export->sheets()[1]->array();

            $this->assertSame(['Amasaman District', 'Odorkor', 'Sowutuom', 'Total supplied'], array_column($rows, 0), 'own region only, no Kumasi, Head Office or regional office');
            $this->assertSame([3874954.22, 3936523.852, 61569.632, 'Entered'], array_slice($rows[0], 1));
            $this->assertSame(['Not yet recorded', 'Not yet recorded', 'Not yet recorded', 'Not entered'], array_slice($rows[1], 1));
            $this->assertSame(61569.632, $rows[3][3]);
            $this->assertSame('1 of 3 districts entered', $rows[3][4]);

            return true;
        });

        $audit = AuditLog::query()->where('action', 'distribution.export_siv_month')->sole();
        $this->assertSame(Region::class, $audit->target_type);
        $this->assertSame($this->accraWest->id, $audit->target_id);
        $this->assertSame(['period' => '2026-10', 'district_count' => 3, 'entered_count' => 1], $audit->metadata);
    }

    public function test_the_year_export_is_one_district_in_reach_and_needs_the_export_permission(): void
    {
        Excel::fake();

        $officer = $this->officer();
        $this->recordAmasaman($officer);

        $this->actingAs($officer)->get(route('distribution.export.year', ['district' => $this->amasaman->id, 'year' => 2026]))->assertOk();

        Excel::assertDownloaded('supply-input-volumes-amasaman-district-2026.xlsx', function (TitledReportExport $export): bool {
            $rows = $export->sheets()[1]->array();

            $this->assertCount(13, $rows, 'twelve months and the total');
            $this->assertSame(['June 2026', 'Not yet recorded', 'Not yet recorded', 'Not yet recorded'], $rows[5]);
            $this->assertSame(['October 2026', 3874954.22, 3936523.852, 61569.632], $rows[9]);
            $this->assertEqualsWithDelta(244329.782, $rows[12][3], 0.0000001);

            return true;
        });

        $audit = AuditLog::query()->where('action', 'distribution.export_siv_year')->sole();
        $this->assertSame(District::class, $audit->target_type);
        $this->assertSame(['year' => 2026, 'row_count' => 4], $audit->metadata);

        $this->actingAs($officer)->get(route('distribution.export.year', ['district' => $this->kumasi->id]))->assertNotFound();

        $manager = $this->districtManager('DM001', $this->amasaman);
        $this->actingAs($manager)->get(route('distribution.export.year', ['district' => $this->amasaman->id]))->assertForbidden();
    }
}
