<?php

namespace Tests\Feature\Assets;

use App\Exports\Assets\AssetImportTemplateExport;
use App\Livewire\Assets\AssetDetail;
use App\Livewire\Assets\AssetsList;
use App\Livewire\Assets\Dashboard;
use App\Models\Department;
use App\Models\District;
use App\Models\Employee;
use App\Models\IctAsset;
use App\Models\IctAssetManufacturer;
use App\Models\IctAssetModel;
use App\Models\User;
use App\Services\Assets\AssetImportService;
use App\Services\Assets\AssetListColumns;
use App\Services\Assets\AssetRecordService;
use App\Services\Assets\AssetSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Assets\Concerns\BuildsAssetFixtures;
use Tests\TestCase;

/** Monitors on screen: screen size, the form picker, the computer's Monitors panel, filters, export, dashboard, upload. */
class MonitorScreensTest extends TestCase
{
    use BuildsAssetFixtures;
    use RefreshDatabase;

    protected District $accra;

    protected District $kumasi;

    protected User $ict;

    protected Employee $ama;

    protected Department $finance;

    protected IctAssetModel $monitorModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedCoreAssetsAccess();

        $this->accra = $this->makeDistrict('Accra Central', 'Greater Accra');
        $this->kumasi = $this->makeDistrict('Kumasi Central', 'Ashanti');
        $this->ict = $this->ictUser($this->accra);
        $this->ama = $this->makeEmployee('E001', 'Ama Mensah', $this->accra);
        $this->finance = Department::query()->firstOrCreate(['department_name' => 'Finance']);

        $dell = IctAssetManufacturer::query()->create(['name' => 'Dell']);
        $this->monitorModel = IctAssetModel::query()->create(['name' => 'P2422H', 'category' => 'MON', 'ict_asset_manufacturer_id' => $dell->id, 'is_active' => true]);
        IctAssetModel::query()->create(['name' => 'Latitude 5420', 'category' => 'Laptop', 'ict_asset_manufacturer_id' => $dell->id, 'is_active' => true]);

        $this->actingAs($this->ict);
    }

    protected function computer(array $overrides = [], ?District $district = null): IctAsset
    {
        return $this->makeAsset($district ?? $this->accra, ['asset_type' => 'PC', ...$overrides]);
    }

    protected function monitor(array $overrides = [], ?District $district = null): IctAsset
    {
        return $this->makeAsset($district ?? $this->accra, ['asset_type' => 'MON', ...$overrides]);
    }

    protected function connect(IctAsset $monitor, IctAsset $computer): void
    {
        app(AssetRecordService::class)->save(['host_asset_id' => $computer->id], 'asset', $monitor->fresh());
    }

    /** The Add Asset form filled in for a monitor. */
    protected function monitorForm(array $overrides = [])
    {
        $component = Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->call('openCreate')
            ->set('form.asset_type', 'MON')
            ->set('form.asset_name', 'Form Screen')
            ->set('form.serial_number', 'FORM-1')
            ->set('form.ict_asset_model_id', $this->monitorModel->id);

        foreach ($overrides as $key => $value) {
            $component->set("form.{$key}", $value);
        }

        return $component;
    }

    // ---- screen size -----------------------------------------------------------------------------------------------

    public function test_a_screen_size_is_saved_for_a_monitor_and_a_blank_one_is_null(): void
    {
        $this->monitorForm(['screen_size_inches' => '23.8', 'department_id' => $this->finance->id, 'district_id' => $this->accra->id])
            ->call('save')->assertHasNoErrors();

        $screen = IctAsset::query()->where('asset_name', 'Form Screen')->firstOrFail();
        $this->assertSame('23.8', $screen->screen_size_inches);

        Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->call('openEdit', $screen->id)
            ->assertSet('form.screen_size_inches', '23.8')
            ->assertSee('Screen size (inches)')
            ->set('form.screen_size_inches', '')
            ->call('save')->assertHasNoErrors();

        $this->assertNull($screen->fresh()->screen_size_inches);
        $this->assertDatabaseHas('ict_assets', ['id' => $screen->id, 'screen_size_inches' => null]);
    }

    public static function badSizes(): array
    {
        return ['too small' => ['9.9'], 'too big' => ['100.1'], 'two decimals' => ['23.85'], 'not a number' => ['large'], 'negative' => ['-24']];
    }

    #[DataProvider('badSizes')]
    public function test_a_bad_screen_size_is_refused_by_the_form_and_the_service(string $size): void
    {
        $this->monitorForm(['screen_size_inches' => $size, 'department_id' => $this->finance->id, 'district_id' => $this->accra->id])
            ->call('save')->assertHasErrors(['form.screen_size_inches']);

        $screen = $this->monitor();

        try {
            app(AssetRecordService::class)->save(['screen_size_inches' => $size], 'asset', $screen);
            $this->fail('The service accepted it.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('form.screen_size_inches', $e->errors());
        }

        $this->assertNull($screen->fresh()->screen_size_inches);
    }

    public function test_a_screen_size_is_cleared_for_any_other_type(): void
    {
        $laptop = app(AssetRecordService::class)->save([
            'asset_name' => 'Laptop With Size', 'serial_number' => 'L-1', 'asset_type' => 'Laptop', 'status' => 'Active',
            'region_id' => $this->accra->region_id, 'screen_size_inches' => '15.6',
        ], 'asset');
        $this->assertNull($laptop->screen_size_inches);

        $screen = $this->monitor(['screen_size_inches' => 24]);
        app(AssetRecordService::class)->save(['asset_type' => 'PRT'], 'asset', $screen);
        $this->assertNull($screen->fresh()->screen_size_inches);

        // A save that says nothing about it keeps it.
        $other = $this->monitor(['screen_size_inches' => 27]);
        app(AssetRecordService::class)->save(['status' => 'Retired'], 'asset', $other);
        $this->assertSame('27.0', $other->fresh()->screen_size_inches);

        Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->call('openCreate')->set('form.asset_type', 'Laptop')
            ->assertDontSee('Screen size (inches)')->assertDontSee('Connected to computer');
    }

    public function test_the_detail_page_shows_the_screen_size_and_the_computer(): void
    {
        $pc = $this->computer(['asset_name' => 'Front Desk PC']);
        $screen = $this->monitor(['screen_size_inches' => 21.5]);
        $this->connect($screen, $pc);

        Livewire::actingAs($this->ict)->test(AssetDetail::class, ['asset' => $screen])
            ->assertSee('21.5 inches')->assertSee('Front Desk PC');
    }

    public function test_the_list_filters_by_screen_size_offering_only_sizes_the_user_can_see(): void
    {
        $small = $this->monitor(['asset_name' => 'Small Screen', 'screen_size_inches' => 19]);
        $big = $this->monitor(['asset_name' => 'Big Screen', 'screen_size_inches' => 27]);
        $this->monitor(['screen_size_inches' => 43], $this->kumasi);

        Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->assertViewHas('screenSizes', ['19', '27'])
            ->set('screen', '27')
            ->assertSee($big->asset_name)->assertDontSee($small->asset_name);
    }

    public function test_screen_size_and_connected_to_are_columns_and_follow_into_the_export(): void
    {
        $this->assertArrayHasKey('screen_size', AssetListColumns::manifest('assets'));
        $this->assertArrayHasKey('connected_to', AssetListColumns::manifest('assets'));

        $pc = $this->computer(['asset_name' => 'Export PC']);
        $screen = $this->monitor(['screen_size_inches' => 23.8]);
        $this->connect($screen, $pc);
        $keys = ['screen_size', 'connected_to'];

        $this->assertSame(['Screen Size (inches)', 'Connected To'], AssetListColumns::exportHeadings('assets', $keys));
        $this->assertSame(['23.8', 'Export PC'], AssetListColumns::exportRow('assets', $keys, $screen->fresh()));
        $this->assertSame(['', ''], AssetListColumns::exportRow('assets', $keys, $pc->fresh()));

        $this->actingAs($this->superAdmin($this->accra));
        $response = $this->get(route('assets.assets.export.excel', ['screen' => '23.8', 'monitors' => 'connected', 'cols' => 'screen_size,connected_to']));
        $response->assertOk();

        $rows = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
        $flat = collect($rows)->flatten()->filter()->map(fn ($v) => (string) $v)->all();
        $this->assertContains('Export PC', $flat);
        $this->assertContains($screen->asset_name, $flat);
        $this->assertNotContains($pc->serial_number, $flat, 'the filters narrow the file to the connected monitor');
    }

    // ---- the form picker -------------------------------------------------------------------------------------------

    public function test_the_picker_offers_only_computers_the_monitor_can_be_connected_to(): void
    {
        $desktop = $this->computer(['asset_name' => 'Pick Desktop']);
        $aio = $this->computer(['asset_name' => 'Pick AIO', 'asset_type' => 'AIO', 'status' => 'In Repair']);
        $this->computer(['asset_name' => 'Pick Damaged', 'status' => 'Damaged']);
        $this->makeAsset($this->accra, ['asset_name' => 'Pick Laptop']);
        $this->computer(['asset_name' => 'Pick Elsewhere'], $this->kumasi);

        $found = Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->call('openCreate')
            ->call('searchComputers', 'Pick')
            ->effects['returns'][0];

        $this->assertSame([$aio->id, $desktop->id], array_column($found, 'value'));
    }

    public function test_connecting_on_the_form_needs_no_holder_department_or_location_and_follows_the_computer(): void
    {
        $pc = $this->computer(['department_id' => $this->finance->id, 'actual_location' => 'Cash office', 'assigned_to_employee_id' => $this->ama->id]);

        $this->monitorForm()
            ->set('form.host_asset_id', $pc->id)
            ->assertSee('These follow the computer')
            ->assertSee('Cash office')
            ->call('save')
            ->assertHasNoErrors();

        $screen = IctAsset::query()->where('asset_name', 'Form Screen')->firstOrFail();
        $this->assertSame($pc->id, $screen->host_asset_id);
        $this->assertSame($this->ama->id, $screen->assigned_to_employee_id);
        $this->assertSame($this->finance->id, $screen->department_id);
        $this->assertSame($this->accra->id, $screen->district_id);
        $this->assertSame('Cash office', $screen->actual_location);
    }

    public function test_editing_a_connected_monitor_keeps_it_following_and_clearing_the_picker_makes_it_spare(): void
    {
        $pc = $this->computer(['department_id' => $this->finance->id, 'assigned_to_employee_id' => $this->ama->id]);
        $screen = $this->monitor(['ict_asset_model_id' => $this->monitorModel->id]);
        $this->connect($screen, $pc);

        Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->call('openEdit', $screen->id)
            ->set('form.tag_no', 'TAG-9')
            ->call('save')->assertHasNoErrors();

        $this->assertSame($pc->id, $screen->fresh()->host_asset_id);
        $this->assertSame($this->ama->id, $screen->fresh()->assigned_to_employee_id);
        $this->assertSame('TAG-9', $screen->fresh()->tag_no);

        Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->call('openEdit', $screen->id)
            ->set('form.host_asset_id', null)
            ->assertSet('form.assigned_to_employee_id', null)
            ->call('save')->assertHasNoErrors();

        $this->assertNull($screen->fresh()->host_asset_id);
        $this->assertNull($screen->fresh()->assigned_to_employee_id);
    }

    public function test_marking_a_connected_monitor_damaged_on_the_form_releases_it_and_says_so(): void
    {
        $pc = $this->computer(['assigned_to_employee_id' => $this->ama->id]);
        $screen = $this->monitor(['asset_name' => 'Cracked One', 'ict_asset_model_id' => $this->monitorModel->id]);
        $this->connect($screen, $pc);

        Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->call('openEdit', $screen->id)
            ->set('form.status', 'Damaged')
            ->set('form.status_reason', 'Cracked')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', fn (string $event, array $params) => $params['type'] === 'warning' && str_contains($params['message'], 'Cracked One'));

        $this->assertNull($screen->fresh()->host_asset_id);
        $this->assertNull($screen->fresh()->assigned_to_employee_id);
    }

    public function test_a_posted_computer_from_another_region_is_a_404(): void
    {
        $elsewhere = $this->computer([], $this->kumasi);

        $this->monitorForm(['department_id' => $this->finance->id, 'district_id' => $this->accra->id])
            ->set('form.host_asset_id', $elsewhere->id)
            ->call('save')
            ->assertStatus(404);

        $this->assertSame(0, IctAsset::query()->where('asset_name', 'Form Screen')->count());
    }

    // ---- the computer's Monitors panel -----------------------------------------------------------------------------

    public function test_the_panel_connects_a_spare_monitor_and_disconnects_it(): void
    {
        $pc = $this->computer(['assigned_to_employee_id' => $this->ama->id]);
        $screen = $this->monitor(['asset_name' => 'Spare One', 'screen_size_inches' => 24]);

        $component = Livewire::actingAs($this->ict)->test(AssetDetail::class, ['asset' => $pc])
            ->assertSee('Monitors')
            ->assertSee('No monitors connected.');

        $this->assertSame([$screen->id], array_column($component->call('searchSpareMonitors', '')->effects['returns'][0], 'value'));

        $component->set('spareMonitorId', $screen->id)
            ->call('connectMonitor')
            ->assertHasNoErrors()
            ->assertSee('Spare One')
            ->assertSee('24"');

        $this->assertSame($pc->id, $screen->fresh()->host_asset_id);
        $this->assertSame($this->ama->id, $screen->fresh()->assigned_to_employee_id);

        $component->call('disconnectMonitor', $screen->id)->assertSee('No monitors connected.');

        $this->assertNull($screen->fresh()->host_asset_id);
        $this->assertNull($screen->fresh()->assigned_to_employee_id);
    }

    public function test_the_panel_does_not_move_a_monitor_that_is_no_longer_spare(): void
    {
        $other = $this->computer();
        $pc = $this->computer();
        $screen = $this->monitor();
        $this->connect($screen, $other);

        Livewire::actingAs($this->ict)->test(AssetDetail::class, ['asset' => $pc])
            ->set('spareMonitorId', $screen->id)
            ->call('connectMonitor')
            ->assertHasErrors(['spareMonitorId']);

        $this->assertSame($other->id, $screen->fresh()->host_asset_id);
    }

    public function test_the_panel_answers_404_for_another_regions_monitor_and_refuses_a_foreign_disconnect(): void
    {
        $pc = $this->computer();
        $foreign = $this->monitor([], $this->kumasi);

        Livewire::actingAs($this->ict)->test(AssetDetail::class, ['asset' => $pc])
            ->set('spareMonitorId', $foreign->id)
            ->call('connectMonitor')
            ->assertStatus(404);

        $mine = $this->monitor();
        $this->connect($mine, $this->computer());

        // A monitor of a different computer cannot be disconnected from this page.
        Livewire::actingAs($this->ict)->test(AssetDetail::class, ['asset' => $pc])
            ->call('disconnectMonitor', $mine->id)
            ->assertStatus(404);

        $this->assertNotNull($mine->fresh()->host_asset_id);
    }

    public function test_a_laptop_has_no_monitors_panel(): void
    {
        $laptop = $this->makeAsset($this->accra);

        Livewire::actingAs($this->ict)->test(AssetDetail::class, ['asset' => $laptop])
            ->assertDontSee('Connected monitors')->assertDontSee('Connect a spare monitor');
    }

    // ---- list filter, dashboard, needs attention -------------------------------------------------------------------

    public function test_the_list_filters_connected_and_spare_monitors_and_names_the_computer(): void
    {
        $pc = $this->computer(['asset_name' => 'Host Desktop']);
        $connected = $this->monitor(['asset_name' => 'Hooked Screen']);
        $this->connect($connected, $pc);
        $spare = $this->monitor(['asset_name' => 'Shelf Screen']);
        $this->monitor(['asset_name' => 'Broken Screen', 'status' => 'Damaged']);

        Livewire::actingAs($this->ict)->test(AssetsList::class)
            ->set('monitors', 'connected')
            ->assertSee('Hooked Screen')->assertSee('Host Desktop')
            ->assertDontSee('Shelf Screen')->assertDontSee('Broken Screen')
            ->set('monitors', 'spare')
            ->assertSee('Shelf Screen')
            ->assertDontSee('Hooked Screen')->assertDontSee('Broken Screen');
    }

    public function test_the_dashboard_shows_no_monitor_card_or_column_and_keeps_monitors_out_of_computers(): void
    {
        $pc = $this->computer();
        $connected = $this->monitor();
        $this->connect($connected, $pc);
        $this->monitor();

        Livewire::actingAs($this->ict)->test(Dashboard::class)
            ->assertViewHas('cards', fn (array $cards) => $cards['computers']['total'] === 1 && ! array_key_exists('MON', $cards['computers']['badges']))
            ->assertViewHas('districtBreakdown', function ($rows) {
                $row = $rows->firstWhere('district_name', 'Accra Central');

                // No column of their own, but they are still assets, so the district total counts them.
                return ! array_key_exists('monitors', $row) && $row['computers'] === 1 && $row['total'] === 3;
            })
            ->assertDontSeeHtml('<th class="num">Monitors</th>')
            ->assertDontSee('Spare:');
    }

    public function test_a_monitor_connected_to_a_lost_computer_needs_attention(): void
    {
        $pc = $this->computer();
        $screen = $this->monitor();
        $this->connect($screen, $pc);
        $this->monitor();

        $summary = app(AssetSummaryService::class);
        $this->assertSame([], $summary->needsAttention(IctAsset::query())->pluck('asset.id')->all());

        app(AssetRecordService::class)->save(['status' => 'Lost'], 'asset', $pc->fresh());

        $rows = $summary->needsAttention(IctAsset::query());
        $this->assertSame([$screen->id], $rows->pluck('asset.id')->all());
        $this->assertSame(['Connected to a Lost computer'], $rows->first()['reasons']);
    }

    // ---- upload ----------------------------------------------------------------------------------------------------

    /** @param  list<array<string, string>>  $rows */
    protected function workbook(array $rows): UploadedFile
    {
        $keys = array_keys(AssetImportService::COLUMNS);
        $sheet = new Spreadsheet;
        $active = $sheet->getActiveSheet();

        foreach ($keys as $c => $key) {
            $active->setCellValueExplicit([$c + 1, 1], AssetImportService::COLUMNS[$key][0], DataType::TYPE_STRING);
        }

        foreach ($rows as $r => $row) {
            foreach ($keys as $c => $key) {
                $active->setCellValueExplicit([$c + 1, $r + 2], (string) ($row[$key] ?? ''), DataType::TYPE_STRING);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'mon').'.xlsx';
        IOFactory::createWriter($sheet, 'Xlsx')->save($path);

        return new UploadedFile($path, 'assets.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    protected function importRow(string $name, string $type, string $model, string $size): array
    {
        return [
            'asset_name' => $name, 'asset_type' => $type, 'manufacturer' => 'Dell', 'model' => $model,
            'screen_size' => $size, 'serial_number' => 'IMP-'.$name, 'department' => 'Finance', 'location' => 'Accra Central',
        ];
    }

    public function test_the_upload_takes_a_screen_size_for_a_monitor_and_refuses_it_elsewhere(): void
    {
        Storage::fake('local');
        $imports = app(AssetImportService::class);

        $token = $imports->stage($this->workbook([
            $this->importRow('Good', 'Monitor', 'P2422H', '23.8'),
            $this->importRow('Blank', 'MON', 'P2422H', ''),
            $this->importRow('OnLaptop', 'Laptop', 'Latitude 5420', '15.6'),
            $this->importRow('TooBig', 'Monitor', 'P2422H', '120'),
            $this->importRow('TooPrecise', 'Monitor', 'P2422H', '23.85'),
        ]), $this->ict);

        $preview = $imports->preview($token, $this->ict);
        $this->assertSame(2, $preview['valid_count']);
        $this->assertSame([4, 5, 6], array_column($preview['errors'], 'row'));
        $this->assertSame(['Screen Size (inches)'], array_values(array_unique(array_column($preview['errors'], 'column'))));
        $this->assertStringContainsString('only for a Monitor', $preview['errors'][0]['message']);

        $result = $imports->confirm($token, $this->ict, true);

        $this->assertSame(2, $result['created']);
        $this->assertSame('23.8', IctAsset::query()->where('asset_name', 'Good')->value('screen_size_inches'));
        $this->assertNull(IctAsset::query()->where('asset_name', 'Blank')->value('screen_size_inches'));
    }

    public function test_the_template_has_the_optional_screen_size_column_with_instructions(): void
    {
        $this->assertSame(['Screen Size (inches)', false, ''], AssetImportService::COLUMNS['screen_size']);
        $this->assertContains('Screen Size (inches)', array_column(AssetImportTemplateExport::instructions(), 0));
    }
}
