<?php

namespace Tests\Feature\Commercial;

use App\Models\ComUpload;
use App\Models\District;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Commercial\BillingUploadService;
use App\Services\Commercial\CategoryGroups;
use App\Services\Commercial\CommercialScope;
use Database\Seeders\CommercialRolePermissionSeeder;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Transport\TransportTestCase;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * Fixtures for the Commercial tests. Reuses the Transport ones (Accra West with Sowutuom, Odorkor and Head Office, which SHARES
 * Accra West's region id; Ashanti with Kumasi; people in a place), adds Amasaman, "Darkuman/ Gbawe District" and the two
 * regional offices, and seeds the Commercial grants. The clock is fixed at 28 November 2026.
 */
abstract class CommercialTestCase extends TransportTestCase
{
    protected District $amasaman;

    protected District $darkuman;

    protected District $regionalOffice;

    protected District $ashantiOffice;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-28 09:00:00');
        Storage::fake('local');
        $this->seed(CommercialRolePermissionSeeder::class);
        // The category groups come from the migration; forget a map a previous test read.
        CategoryGroups::flush();

        $this->amasaman = District::query()->create(['region_id' => $this->accraWest->id, 'district_name' => 'Amasaman District']);
        $this->darkuman = District::query()->create(['region_id' => $this->accraWest->id, 'district_name' => 'Darkuman/ Gbawe District']);
        $this->regionalOffice = District::query()->create(['region_id' => $this->accraWest->id, 'district_name' => 'Accra West Regional Office']);
        $this->ashantiOffice = District::query()->create(['region_id' => $this->ashanti->id, 'district_name' => 'Ashanti Regional Office']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function scope(): CommercialScope
    {
        return app(CommercialScope::class);
    }

    /** A Regional Commercial Manager, based at the Accra West Regional Office unless told otherwise. */
    protected function rcom(string $staffId = 'RC001', ?District $district = null): User
    {
        return $this->person($staffId, $district ?? $this->regionalOffice, ['employee', 'regional_commercial_manager']);
    }

    /** A Commercial Officer, at the Accra West Regional Office unless told otherwise. */
    protected function officer(string $staffId = 'CO001', ?District $district = null): User
    {
        return $this->person($staffId, $district ?? $this->regionalOffice, ['employee', 'commercial_officer']);
    }

    protected function districtManager(string $staffId, District $district): User
    {
        return $this->person($staffId, $district, ['employee', 'district_manager']);
    }

    /** A user whose only extra role carries just these commercial permissions (and the module). */
    protected function holder(string $staffId, District $district, array $permissions): User
    {
        $role = Role::query()->create(['name' => 'com_'.strtolower($staffId), 'display_name' => 'Com '.$staffId, 'is_system' => false]);
        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id'));
        DB::table('module_access')->updateOrInsert(['role_id' => $role->id, 'module' => Permission::MODULE_COMMERCIAL], ['can_access' => true]);

        return $this->person($staffId, $district, ['employee', $role->name]);
    }

    protected function uploads(): BillingUploadService
    {
        return app(BillingUploadService::class);
    }

    /** Writes the workbook to a temporary .xlsx and hands it to the upload service as the user (the job runs on `sync`). */
    protected function upload(User $user, BillingWorkbook $workbook, int|string|null $regionId = null): ComUpload
    {
        $path = tempnam(sys_get_temp_dir(), 'com').'.xlsx';
        $workbook->write($path);

        try {
            return $this->uploadPath($user, $path, $regionId);
        } finally {
            @unlink($path);
        }
    }

    /** Uploads a file already written (the same bytes can be uploaded twice). */
    protected function uploadPath(User $user, string $path, int|string|null $regionId = null): ComUpload
    {
        $this->actingAs($user);
        $copy = tempnam(sys_get_temp_dir(), 'com').'.xlsx';
        copy($path, $copy);

        return $this->uploads()->stage($user, new UploadedFile($copy, 'billing-report.xlsx', null, null, true), $regionId)->fresh();
    }

    /** Uploads and publishes a month as the RCOM of Accra West (or the user given). */
    protected function publishMonth(BillingWorkbook $workbook, ?User $user = null): ComUpload
    {
        $user ??= $this->rcom();
        $upload = $this->upload($user, $workbook);
        $this->assertSame(0, $upload->blocker_count, json_encode($upload->checks));

        return $this->uploads()->publish($user, $upload->id)->fresh();
    }

    /**
     * A small Accra West month: Amasaman 4601 (two Private customers and one Others), Sowutuom 4601 (the same code in another
     * district: a different route) and Odorkor 2202.
     */
    protected function sampleMonth(string $period = 'July-2026 - July-2026'): BillingWorkbook
    {
        return BillingWorkbook::make()->period($period)
            ->route('AMASAMAN', '4601', [
                BillingWorkbook::customer('100000000001'),
                BillingWorkbook::customer('100000000002', ['paid_this_month' => 0, 'last_pay_date' => new DateTimeImmutable('2026-03-01')]),
                BillingWorkbook::customer('100000000003', ['service_category' => '651', 'account_name' => 'Others Ltd']),
            ])
            ->route('SOWUTUOM', '4601', [
                BillingWorkbook::customer('200000000001', ['consume' => 20, 'water_charge' => 200]),
            ])
            ->route('ODORKOR', '2202', [
                BillingWorkbook::customer('300000000001', ['paid_this_month' => 300]),
            ]);
    }

    /** @return list<int> */
    protected function ids($models): array
    {
        return collect($models)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }
}
