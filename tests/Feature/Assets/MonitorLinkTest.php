<?php

namespace Tests\Feature\Assets;

use App\Livewire\Assets\AssetDetail;
use App\Livewire\Assets\AssetsList;
use App\Livewire\Assets\Audits\AuditShow;
use App\Livewire\Assets\IssueReports;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\District;
use App\Models\Employee;
use App\Models\IctAsset;
use App\Models\IctAssetAssignment;
use App\Models\IctAssetAudit;
use App\Models\IctAssetIssueReport;
use App\Models\IctAssetTransfer;
use App\Models\Role;
use App\Models\User;
use App\Services\Assets\AssetAssignmentService;
use App\Services\Assets\AssetAuditService;
use App\Services\Assets\AssetRecordService;
use App\Services\Assets\MonitorOutcome;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Assets\Concerns\BuildsAssetFixtures;
use Tests\TestCase;

/**
 * Monitors connected to computers: what may be connected, what a connected monitor takes from its computer, what
 * releases it, on every save path, with its history. The rules live in MonitorLinkService, reached through
 * AssetRecordService.
 */
class MonitorLinkTest extends TestCase
{
    use BuildsAssetFixtures;
    use RefreshDatabase;

    protected District $accra;

    protected District $tema;

    protected District $kumasi;

    protected User $ict;

    protected Employee $ama;

    protected Employee $kofi;

    protected Department $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedCoreAssetsAccess();

        $this->accra = $this->makeDistrict('Accra Central', 'Greater Accra');
        $this->tema = $this->makeDistrict('Tema', 'Greater Accra');
        $this->kumasi = $this->makeDistrict('Kumasi Central', 'Ashanti');
        $this->ict = $this->ictUser($this->accra);
        $this->ama = $this->makeEmployee('E001', 'Ama Mensah', $this->accra);
        $this->kofi = $this->makeEmployee('E002', 'Kofi Boateng', $this->accra);
        $this->finance = Department::query()->firstOrCreate(['department_name' => 'Finance']);

        $this->actingAs($this->ict);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    protected function computer(array $overrides = [], ?District $district = null): IctAsset
    {
        return $this->makeAsset($district ?? $this->accra, ['asset_type' => 'PC', ...$overrides]);
    }

    protected function monitor(array $overrides = [], ?District $district = null): IctAsset
    {
        return $this->makeAsset($district ?? $this->accra, ['asset_type' => IctAsset::MONITOR_TYPE, ...$overrides]);
    }

    /** A save through the one write path; returns what it did to monitors. */
    protected function save(IctAsset $asset, array $data, ?string $kind = null): MonitorOutcome
    {
        $records = app(AssetRecordService::class);
        $records->save($data, $asset->device_category, $asset->fresh(), $kind);

        return $records->monitorOutcome();
    }

    protected function connect(IctAsset $monitor, IctAsset $computer): MonitorOutcome
    {
        return $this->save($monitor, ['host_asset_id' => $computer->id]);
    }

    /** A computer held by Ama with one monitor connected to it. @return array{0: IctAsset, 1: IctAsset} */
    protected function pair(array $computer = [], array $monitor = []): array
    {
        $pc = $this->computer($computer);
        app(AssetAssignmentService::class)->assign($pc, $this->ama->id, $this->ict, true);
        $screen = $this->monitor($monitor);
        $this->connect($screen, $pc);

        return [$pc->fresh(), $screen->fresh()];
    }

    protected function assertReleased(IctAsset $monitor): void
    {
        $fresh = $monitor->fresh();
        $this->assertNull($fresh->host_asset_id, 'still connected');
        $this->assertNull($fresh->assigned_to_employee_id, 'still held');
        $this->assertFalse((bool) $fresh->is_general_use);
        $this->assertSame(0, IctAssetAssignment::query()->where('ict_asset_id', $monitor->id)->where('is_current', 1)->count());
    }

    protected function assertRefused(callable $action, string $messagePart): void
    {
        try {
            $action();
            $this->fail('The change was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($messagePart, implode(' ', $e->validator->errors()->all()));
        }
    }

    // ---- the type --------------------------------------------------------------------------------------------------

    public function test_a_monitor_is_an_asset_type_that_is_not_issued_to_a_person_and_has_no_ups_processor_or_rack(): void
    {
        $this->assertSame('Monitor', IctAsset::ASSET_TYPES['asset']['MON']);
        $this->assertSame(['PC', 'AIO'], IctAsset::MONITOR_HOST_TYPES);
        $this->assertFalse(IctAsset::isPersonallyAssignedType('MON'));
        $this->assertFalse(IctAsset::supportsUps('asset', 'MON'));
        $this->assertFalse(IctAsset::supportsProcessor('asset', 'MON'));
        $this->assertFalse(IctAsset::supportsRack('asset', 'MON'));
    }

    public function test_spare_means_an_active_monitor_with_no_computer_no_holder_and_not_general_use(): void
    {
        $spare = $this->monitor();
        $this->monitor(['status' => IctAsset::STATUS_DAMAGED]);
        $this->monitor(['assigned_to_employee_id' => $this->ama->id]);
        $this->monitor(['is_general_use' => true]);
        $this->pair();
        $this->computer();

        $this->assertSame([$spare->id], IctAsset::query()->spareMonitors()->pluck('id')->all());
    }

    // ---- connecting ------------------------------------------------------------------------------------------------

    public static function hostsThatAccept(): array
    {
        return [
            'desktop' => ['PC', 'Active'],
            'all-in-one' => ['AIO', 'Active'],
            'desktop in repair' => ['PC', 'In Repair'],
        ];
    }

    #[DataProvider('hostsThatAccept')]
    public function test_a_monitor_connects_to_a_desktop_or_all_in_one_that_is_active_or_in_repair(string $type, string $status): void
    {
        $pc = $this->computer(['asset_type' => $type, 'status' => $status]);
        $screen = $this->monitor();

        $this->connect($screen, $pc);

        $this->assertSame($pc->id, $screen->fresh()->host_asset_id);
        $this->assertSame([$screen->id], $pc->monitors()->pluck('id')->all());
        $this->assertSame($pc->id, $screen->fresh()->host->id);
    }

    public static function hostsThatRefuse(): array
    {
        return [
            'laptop' => [['asset_type' => 'Laptop'], 'desktop or an all-in-one'],
            'server' => [['asset_type' => 'Server'], 'desktop or an all-in-one'],
            'damaged desktop' => [['status' => 'Damaged'], 'Active or In Repair'],
            'retired desktop' => [['status' => 'Retired'], 'Active or In Repair'],
            'lost desktop' => [['status' => 'Lost'], 'Active or In Repair'],
        ];
    }

    #[DataProvider('hostsThatRefuse')]
    public function test_a_computer_that_cannot_take_a_monitor_is_refused(array $host, string $message): void
    {
        $pc = $this->computer($host);
        $screen = $this->monitor();

        $this->assertRefused(fn () => $this->connect($screen, $pc), $message);
        $this->assertNull($screen->fresh()->host_asset_id);
        $this->assertSame(0, IctAssetTransfer::query()->count());
    }

    public function test_only_an_active_monitor_can_be_connected_and_only_a_monitor(): void
    {
        $pc = $this->computer();

        foreach (['Damaged', 'Retired', 'Lost', 'In Repair'] as $status) {
            $screen = $this->monitor(['status' => $status]);
            $this->assertRefused(fn () => $this->connect($screen, $pc), 'Only an Active monitor');
        }

        $laptop = $this->makeAsset($this->accra);
        $this->assertRefused(fn () => $this->connect($laptop, $pc), 'Only a monitor');
        $this->assertSame(0, IctAsset::query()->whereNotNull('host_asset_id')->count());
    }

    public function test_a_computer_in_another_region_is_a_404_for_a_regional_user(): void
    {
        $elsewhere = $this->computer([], $this->kumasi);
        $screen = $this->monitor();

        $this->expectException(ModelNotFoundException::class);
        $this->connect($screen, $elsewhere);
    }

    public function test_a_monitor_in_another_region_is_a_404_for_a_regional_user(): void
    {
        $pc = $this->computer([], $this->kumasi);
        $screen = $this->monitor([], $this->kumasi);

        $this->expectException(ModelNotFoundException::class);
        $this->connect($screen, $pc);
    }

    public function test_even_a_super_admin_cannot_connect_across_regions(): void
    {
        $this->actingAs($this->superAdmin($this->accra));
        $pc = $this->computer([], $this->kumasi);
        $screen = $this->monitor();

        $this->assertRefused(fn () => $this->connect($screen, $pc), "not in this monitor's region");
    }

    public function test_connecting_needs_the_edit_permission(): void
    {
        $pc = $this->computer();
        $screen = $this->monitor();
        $role = Role::query()->where('name', 'ict_team')->firstOrFail();
        $role->permissions()->detach($role->permissions()->where('name', 'assets.edit')->pluck('permissions.id'));
        $this->actingAs($this->ict->fresh());

        try {
            $this->connect($screen, $pc);
            $this->fail('Connected without assets.edit.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertNull($screen->fresh()->host_asset_id);
    }

    public function test_only_a_link_that_changes_is_judged(): void
    {
        [$pc, $screen] = $this->pair();
        $this->save($pc, ['status' => IctAsset::STATUS_LOST]);

        // The computer could not take a NEW monitor now, but an unrelated edit of this one is not blocked.
        $this->save($screen, ['host_asset_id' => $pc->id, 'notes' => 'Has a scratch']);

        $this->assertSame($pc->id, $screen->fresh()->host_asset_id);
        $this->assertSame('Has a scratch', $screen->fresh()->notes);
    }

    public function test_a_new_monitor_can_be_created_already_connected(): void
    {
        $pc = $this->computer(['department_id' => $this->finance->id, 'actual_location' => 'Room 4']);
        app(AssetAssignmentService::class)->assign($pc, $this->ama->id, $this->ict, true);

        $screen = app(AssetRecordService::class)->save([
            'asset_name' => 'New Screen',
            'serial_number' => 'NEW-1',
            'asset_type' => 'MON',
            'status' => 'Active',
            'region_id' => $this->accra->region_id,
            'host_asset_id' => $pc->id,
        ], 'asset');

        $this->assertSame($pc->id, $screen->host_asset_id);
        $this->assertSame($this->ama->id, $screen->assigned_to_employee_id);
        $this->assertSame($this->accra->id, $screen->district_id);
        $this->assertSame($this->finance->id, $screen->department_id);
        $this->assertSame('Room 4', $screen->actual_location);
    }

    // ---- following the computer ------------------------------------------------------------------------------------

    public function test_a_connected_monitor_takes_the_computers_place_department_and_holder(): void
    {
        [, $screen] = $this->pair(
            ['district_id' => $this->tema->id, 'department_id' => $this->finance->id, 'actual_location' => 'Room 9'],
            ['actual_location' => 'Store'],
        );

        $this->assertSame($this->tema->id, $screen->district_id);
        $this->assertSame($this->finance->id, $screen->department_id);
        $this->assertSame('Room 9', $screen->actual_location);
        $this->assertSame($this->ama->id, $screen->assigned_to_employee_id);
        $this->assertSame($this->ama->id, IctAssetAssignment::query()->where('ict_asset_id', $screen->id)->where('is_current', 1)->value('employee_id'));
    }

    public function test_moving_the_computer_moves_its_monitors_and_records_it(): void
    {
        [$pc, $screen] = $this->pair();

        $this->save($pc, ['district_id' => $this->tema->id, 'department_id' => $this->finance->id, 'actual_location' => 'Annex']);

        $fresh = $screen->fresh();
        $this->assertSame($this->tema->id, $fresh->district_id);
        $this->assertSame($this->finance->id, $fresh->department_id);
        $this->assertSame('Annex', $fresh->actual_location);
        $this->assertTrue(IctAssetTransfer::query()->where('ict_asset_id', $screen->id)->where('to_district_id', $this->tema->id)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'monitor_follow')->where('target_id', $screen->id)->exists());
    }

    public function test_a_handover_of_the_computer_is_a_handover_of_the_monitor(): void
    {
        [$pc, $screen] = $this->pair();

        $this->save($pc, ['assigned_to_employee_id' => $this->kofi->id], AssetAssignmentService::KIND_REASSIGNED);

        $this->assertSame($this->kofi->id, $screen->fresh()->assigned_to_employee_id);
        $this->assertSame($this->ama->id, $screen->fresh()->previousHolder()?->id);
        $this->assertSame('reassigned', IctAssetAssignment::query()->where('ict_asset_id', $screen->id)->where('employee_id', $this->ama->id)->value('end_reason'));
    }

    public function test_a_correction_on_the_computer_is_a_correction_on_the_monitor(): void
    {
        [$pc, $screen] = $this->pair();

        $this->save($pc, ['assigned_to_employee_id' => $this->kofi->id], AssetAssignmentService::KIND_CORRECTION);

        $this->assertSame($this->kofi->id, $screen->fresh()->assigned_to_employee_id);
        $this->assertNull($screen->fresh()->previousHolder(), 'a person picked by mistake is not a previous holder');
        $this->assertSame('corrected', IctAssetAssignment::query()->where('ict_asset_id', $screen->id)->where('employee_id', $this->ama->id)->value('end_reason'));
    }

    public function test_clearing_the_computers_holder_or_making_it_general_use_clears_the_monitors(): void
    {
        [$pc, $screen] = $this->pair();
        $this->save($pc, ['assigned_to_employee_id' => null]);
        $this->assertNull($screen->fresh()->assigned_to_employee_id);
        $this->assertSame($pc->id, $screen->fresh()->host_asset_id);

        [$shared, $other] = $this->pair();
        $this->save($shared, ['is_general_use' => true]);
        $this->assertTrue($other->fresh()->is_general_use);
        $this->assertNull($other->fresh()->assigned_to_employee_id);
        $this->assertSame($shared->id, $other->fresh()->host_asset_id);
    }

    public function test_an_inactive_holder_leaves_the_monitor_unassigned_with_a_warning_and_the_save_succeeds(): void
    {
        $pc = $this->computer(['assigned_to_employee_id' => $this->ama->id]);
        $this->ama->forceFill(['is_active' => false])->saveQuietly();
        $screen = $this->monitor();

        $outcome = $this->connect($screen, $pc);

        $this->assertSame($pc->id, $screen->fresh()->host_asset_id);
        $this->assertNull($screen->fresh()->assigned_to_employee_id);
        $this->assertStringContainsString('left unassigned', (string) $outcome->message());
        $this->assertStringContainsString('no longer active', (string) $outcome->message());

        // The computer's own save is never failed by it.
        $this->save($pc, ['notes' => 'Edited']);
        $this->assertSame('Edited', $pc->fresh()->notes);
    }

    public function test_a_holder_outside_a_scoped_users_region_leaves_the_monitor_unassigned(): void
    {
        $outsider = $this->makeEmployee('E900', 'Yaw Outside', $this->kumasi);
        $pc = $this->computer(['assigned_to_employee_id' => $outsider->id]);
        $screen = $this->monitor();

        $outcome = $this->connect($screen, $pc);

        $this->assertNull($screen->fresh()->assigned_to_employee_id);
        $this->assertStringContainsString('outside your region', (string) $outcome->message());
    }

    public function test_a_connected_monitor_cannot_be_given_its_own_holder_or_place(): void
    {
        [, $screen] = $this->pair();

        $this->save($screen, ['assigned_to_employee_id' => $this->kofi->id, 'district_id' => $this->tema->id], AssetAssignmentService::KIND_REASSIGNED);

        $this->assertSame($this->ama->id, $screen->fresh()->assigned_to_employee_id);
        $this->assertSame($this->accra->id, $screen->fresh()->district_id);
    }

    // ---- what releases a monitor -----------------------------------------------------------------------------------

    public static function computerChangesThatRelease(): array
    {
        return [
            'damaged' => [['status' => 'Damaged', 'status_reason' => 'Burnt board'], 'Computer marked Damaged'],
            'retired' => [['status' => 'Retired'], 'Computer marked Retired'],
            'no longer a desktop' => [['asset_type' => 'Laptop'], 'no longer a desktop'],
        ];
    }

    #[DataProvider('computerChangesThatRelease')]
    public function test_a_computer_that_is_damaged_retired_or_no_longer_a_desktop_releases_its_monitors(array $change, string $reason): void
    {
        [$pc, $screen] = $this->pair(['actual_location' => 'Room 2'], ['asset_name' => 'Screen A']);
        $second = $this->monitor(['asset_name' => 'Screen B']);
        $this->connect($second, $pc);

        $outcome = $this->save($pc, $change);

        $this->assertReleased($screen);
        $this->assertReleased($second);
        $this->assertSame(['Screen A', 'Screen B'], $outcome->released);
        $this->assertStringContainsString('Screen A, Screen B', (string) $outcome->message());
        // Status and place stay.
        $this->assertSame(IctAsset::STATUS_ACTIVE, $screen->fresh()->status);
        $this->assertSame($this->accra->id, $screen->fresh()->district_id);
        $this->assertSame('Room 2', $screen->fresh()->actual_location);
        // The holder had it, so they are the previous holder.
        $this->assertSame($this->ama->id, $screen->fresh()->previousHolder()?->id);
        $this->assertTrue(IctAssetTransfer::query()->where('ict_asset_id', $screen->id)->where('transfer_type', 'disconnected')->where('reason', 'like', "%{$reason}%")->exists());
    }

    public static function computerStatusesThatKeep(): array
    {
        return ['in repair' => ['In Repair'], 'lost' => ['Lost']];
    }

    #[DataProvider('computerStatusesThatKeep')]
    public function test_a_computer_in_repair_or_lost_keeps_its_monitors(string $status): void
    {
        [$pc, $screen] = $this->pair();

        $outcome = $this->save($pc, ['status' => $status]);

        $this->assertSame($pc->id, $screen->fresh()->host_asset_id);
        $this->assertSame($this->ama->id, $screen->fresh()->assigned_to_employee_id);
        $this->assertNull($outcome->message());
    }

    public static function monitorChangesThatRelease(): array
    {
        return [
            'damaged' => [['status' => 'Damaged', 'status_reason' => 'Cracked']],
            'retired' => [['status' => 'Retired']],
            'lost' => [['status' => 'Lost']],
            'in repair' => [['status' => 'In Repair']],
            'another type' => [['asset_type' => 'PRT']],
        ];
    }

    #[DataProvider('monitorChangesThatRelease')]
    public function test_a_monitor_that_is_not_active_or_not_a_monitor_is_released(array $change): void
    {
        [$pc, $screen] = $this->pair();

        $outcome = $this->save($screen, $change);

        $this->assertReleased($screen);
        $this->assertSame([$screen->asset_name], $outcome->released);
        // The computer is not touched.
        $this->assertSame($this->ama->id, $pc->fresh()->assigned_to_employee_id);
        $this->assertSame(IctAsset::STATUS_ACTIVE, $pc->fresh()->status);
    }

    public function test_disconnecting_by_hand_leaves_a_spare_unless_a_holder_is_chosen_in_the_same_save(): void
    {
        [, $screen] = $this->pair();

        $outcome = $this->save($screen, ['host_asset_id' => null]);

        $this->assertReleased($screen);
        $this->assertNull($outcome->message(), 'the person asked for it, so there is nothing to announce');
        $this->assertSame([$screen->id], IctAsset::query()->spareMonitors()->pluck('id')->all());

        [, $other] = $this->pair();
        $this->save($other, ['host_asset_id' => null, 'assigned_to_employee_id' => $this->kofi->id], AssetAssignmentService::KIND_REASSIGNED);
        $this->assertNull($other->fresh()->host_asset_id);
        $this->assertSame($this->kofi->id, $other->fresh()->assigned_to_employee_id);
    }

    public function test_moving_a_monitor_to_another_computer_records_both_ends(): void
    {
        [$first, $screen] = $this->pair();
        $second = $this->computer();

        $this->connect($screen, $second);

        $this->assertSame($second->id, $screen->fresh()->host_asset_id);
        $this->assertNull($screen->fresh()->assigned_to_employee_id, 'the new computer has no holder');
        $this->assertTrue(IctAssetTransfer::query()->where('ict_asset_id', $first->id)->where('transfer_type', 'disconnected')->where('related_asset_id', $screen->id)->exists());
        $this->assertTrue(IctAssetTransfer::query()->where('ict_asset_id', $second->id)->where('transfer_type', 'connected')->where('related_asset_id', $screen->id)->exists());
    }

    // ---- the status-only save paths --------------------------------------------------------------------------------

    /** A stock check of the user's own region (a scoped ICT user cannot open a wider one). */
    protected function startStockCheck(): IctAssetAudit
    {
        return app(AssetAuditService::class)->start(['region_id' => $this->accra->region_id], 'Count', $this->ict->id);
    }

    public function test_the_issue_popup_applies_the_same_rules(): void
    {
        [$pc, $screen] = $this->pair();

        $report = IctAssetIssueReport::query()->create([
            'title' => 'Will not start',
            'issue_type' => 'Computer',
            'issue_subtype' => "Won't boot",
            'status' => 'Open',
            'linked_asset_id' => $pc->id,
            'reporting_region_id' => $this->accra->region_id,
            'reporting_district_id' => $this->accra->id,
        ]);

        // The popup that asks about the linked device when its report is resolved.
        Livewire::actingAs($this->ict)->test(IssueReports::class)
            ->call('openEdit', $report->id)
            ->set('form.status', 'Resolved')
            ->call('save')
            ->assertSet('statusPromptAssetId', $pc->id)
            ->set('statusPromptChoice', 'Damaged')
            ->set('statusPromptReason', 'Will not boot')
            ->call('applyStatusPrompt')
            ->assertHasNoErrors()
            ->assertDispatched('toast', fn (string $event, array $params) => str_contains($params['message'], $screen->asset_name));

        $this->assertReleased($screen);
    }

    public function test_a_stock_checks_damaged_result_applies_the_same_rules_to_computer_and_monitor(): void
    {
        [$pc, $screen] = $this->pair();
        [$other, $otherScreen] = $this->pair();
        $audit = $this->startStockCheck();
        $line = fn (IctAsset $asset) => $audit->lines()->where('ict_asset_id', $asset->id)->firstOrFail();

        Livewire::actingAs($this->ict)->test(AuditShow::class, ['audit' => $audit])
            ->call('openRecord', $line($pc)->id, 'damaged')
            ->set('reason', 'Water damage')
            ->call('saveRecord')
            ->assertHasNoErrors()
            ->assertDispatched('toast', fn (string $event, array $params) => str_contains($params['message'], $screen->asset_name));

        $this->assertReleased($screen);

        app(AssetAuditService::class)->recordResult($line($otherScreen), 'damaged', [], 'Cracked', $this->ict->id);
        $this->assertReleased($otherScreen);
        $this->assertSame(IctAsset::STATUS_DAMAGED, $otherScreen->fresh()->status);
        $this->assertSame(IctAsset::STATUS_ACTIVE, $other->fresh()->status);
    }

    public function test_a_stock_check_correction_of_a_computer_carries_to_its_monitor(): void
    {
        [$pc, $screen] = $this->pair();
        $audits = app(AssetAuditService::class);
        $audit = $this->startStockCheck();
        $line = $audit->lines()->where('ict_asset_id', $pc->id)->firstOrFail();

        $audits->recordResult($line, 'mismatch', ['assigned_to_employee_id' => $this->kofi->id, 'district_id' => $this->tema->id], 'Moved desks', $this->ict->id);
        $audits->applyCorrection($line->fresh(), $this->ict->id);

        $this->assertSame($this->kofi->id, $screen->fresh()->assigned_to_employee_id);
        $this->assertSame($this->tema->id, $screen->fresh()->district_id);
        $this->assertSame($this->ama->id, $screen->fresh()->previousHolder()?->id);
    }

    public function test_a_stock_check_correction_with_a_status_releases_monitors(): void
    {
        [$pc, $screen] = $this->pair();
        $audits = app(AssetAuditService::class);
        $audit = $this->startStockCheck();
        $line = $audit->lines()->where('ict_asset_id', $pc->id)->firstOrFail();

        $audits->recordResult($line, 'mismatch', ['status' => 'Retired', 'assigned_to_employee_id' => $this->ama->id, 'district_id' => $this->accra->id], 'Scrapped', $this->ict->id);
        $outcome = $audits->applyCorrection($line->fresh(), $this->ict->id);

        $this->assertReleased($screen);
        $this->assertSame([$screen->asset_name], $outcome->released);
    }

    public function test_a_stock_check_correction_on_a_connected_monitor_says_it_follows_the_computer(): void
    {
        [, $screen] = $this->pair();
        $audits = app(AssetAuditService::class);
        $audit = $this->startStockCheck();
        $line = $audit->lines()->where('ict_asset_id', $screen->id)->firstOrFail();

        $audits->recordResult($line, 'mismatch', ['assigned_to_employee_id' => $this->kofi->id, 'district_id' => $this->accra->id], 'Someone else has it', $this->ict->id);
        $outcome = $audits->applyCorrection($line->fresh(), $this->ict->id);

        $this->assertSame($this->ama->id, $screen->fresh()->assigned_to_employee_id);
        $this->assertStringContainsString('follow that computer', (string) $outcome->message());
    }

    // ---- history and audit -----------------------------------------------------------------------------------------

    public function test_history_reads_correctly_from_both_sides(): void
    {
        $pc = $this->computer(['asset_name' => 'Desk PC']);
        $screen = $this->monitor(['asset_name' => 'Desk Screen']);
        $this->connect($screen, $pc);
        $this->save($pc, ['status' => 'Retired']);

        $lines = fn (IctAsset $asset) => $asset->transfers()->with(['asset', 'relatedAsset'])->get()
            ->whereIn('transfer_type', ['connected', 'disconnected'])->map->summary()->sort()->values()->all();

        $this->assertSame(['Connected to computer Desk PC', 'Disconnected from computer Desk PC (Computer marked Retired)'], $lines($screen));
        $this->assertSame(['Monitor Desk Screen connected', 'Monitor Desk Screen disconnected (Computer marked Retired)'], $lines($pc));

        Livewire::actingAs($this->ict)->test(AssetDetail::class, ['asset' => $pc])->assertSee('Monitor Desk Screen disconnected');
        Livewire::actingAs($this->ict)->test(AssetDetail::class, ['asset' => $screen])->assertSee('Disconnected from computer Desk PC');
    }

    public function test_history_still_reads_when_the_computer_changed_type(): void
    {
        [$pc, $screen] = $this->pair(['asset_name' => 'Was A Desktop'], ['asset_name' => 'Old Screen']);
        $this->save($pc, ['asset_type' => 'Laptop']);

        $disconnected = fn (IctAsset $asset) => $asset->transfers()->with(['asset', 'relatedAsset'])->where('transfer_type', 'disconnected')->get()->first()->summary();

        $this->assertStringStartsWith('Disconnected from computer Was A Desktop', $disconnected($screen));
        $this->assertStringStartsWith('Monitor Old Screen disconnected', $disconnected($pc));
    }

    public function test_the_audit_rows_hold_ids_and_codes_only(): void
    {
        [$pc, $screen] = $this->pair(['asset_name' => 'Secret PC Name'], ['asset_name' => 'Secret Screen Name']);
        $this->save($pc, ['status' => 'Damaged', 'status_reason' => 'Broken']);

        $rows = AuditLog::query()->whereIn('action', ['monitor_connect', 'monitor_disconnect', 'monitor_follow'])->get();

        $this->assertEqualsCanonicalizing(['monitor_connect', 'monitor_disconnect'], $rows->pluck('action')->unique()->all());

        foreach ($rows as $row) {
            $json = json_encode($row->getAttributes());
            $this->assertStringNotContainsString('Secret', $json);
            $this->assertStringNotContainsString($screen->serial_number, $json);
            $this->assertStringNotContainsString('Ama', $json);
        }
    }

    // ---- delete ----------------------------------------------------------------------------------------------------

    public function test_a_connected_monitor_and_a_computer_with_monitors_cannot_be_deleted(): void
    {
        $pc = $this->computer();
        $screen = $this->monitor(['host_asset_id' => null]);
        // Linked directly, so there is no history to refuse it for: the link itself is the reason.
        $screen->forceFill(['host_asset_id' => $pc->id])->save();

        $this->assertContains('it is connected to a computer', AssetRecordService::deletionBlockers($screen->fresh()));
        $this->assertContains('it has a monitor connected to it', AssetRecordService::deletionBlockers($pc->fresh()));

        Livewire::actingAs($this->superAdmin($this->accra))->test(AssetsList::class)
            ->call('confirmDelete', $pc->id)->call('deleteAsset')->assertHasErrors(['delete'])
            ->call('confirmDelete', $screen->id)->call('deleteAsset')->assertHasErrors(['delete']);

        $this->assertSame(2, IctAsset::query()->whereKey([$pc->id, $screen->id])->count());
    }
}
