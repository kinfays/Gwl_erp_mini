<?php

namespace Tests\Feature\Assets;

use App\Livewire\Assets\AssetDetail;
use App\Livewire\Assets\NetworkList;
use App\Livewire\Assets\PhonesList;
use App\Models\AuditLog;
use App\Models\District;
use App\Models\IctAsset;
use App\Models\User;
use App\Services\Assets\AssetImportProfile;
use App\Services\Assets\AssetRecordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Feature\Assets\Concerns\BuildsAssetFixtures;
use Tests\TestCase;

/** "Actual Location" of a POS terminal and "Phone Number" of a MiFi: only those types keep them. */
class PosLocationAndMiFiNumberTest extends TestCase
{
    use BuildsAssetFixtures;
    use RefreshDatabase;

    protected District $accra;

    protected User $ict;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seedCoreAssetsAccess();

        $this->accra = $this->makeDistrict('Accra Central', 'Greater Accra');
        $this->ict = $this->superAdmin($this->accra);
        $this->actingAs($this->ict);
    }

    // ---------------------------------------------------------------- Forms

    public function test_a_pos_actual_location_is_saved_loaded_edited_and_reset(): void
    {
        Livewire::test(PhonesList::class)
            ->call('openCreate')
            ->assertDontSeeHtml('wire:model.defer="form.actual_location"')
            ->set('form.asset_type', 'POS')
            ->assertSeeHtml('wire:model.defer="form.actual_location"')
            ->set('form.asset_name', 'Counter POS')
            ->set('form.actual_location', 'Cash office, counter 2')
            ->call('save')
            ->assertHasNoErrors();

        $pos = IctAsset::query()->where('asset_name', 'Counter POS')->firstOrFail();
        $this->assertSame('Cash office, counter 2', $pos->actual_location);

        Livewire::test(PhonesList::class)
            ->call('openEdit', $pos->id)
            ->assertSet('form.actual_location', 'Cash office, counter 2')
            ->set('form.actual_location', 'Front desk')
            ->call('save')
            ->assertHasNoErrors()
            ->call('openCreate')
            ->assertSet('form.actual_location', '');

        $this->assertSame('Front desk', $pos->fresh()->actual_location);
    }

    public function test_a_mifi_phone_number_is_saved_with_its_leading_zero_loaded_edited_and_reset(): void
    {
        Livewire::test(NetworkList::class)
            ->call('openCreate')
            ->assertDontSeeHtml('wire:model.defer="form.device_phone_number"')
            ->set('form.asset_type', 'MiFi')
            ->assertSeeHtml('wire:model.defer="form.device_phone_number"')
            ->set('form.asset_name', 'Field MiFi')
            ->set('form.device_phone_number', '0244000111')
            ->call('save')
            ->assertHasNoErrors();

        $mifi = IctAsset::query()->where('asset_name', 'Field MiFi')->firstOrFail();
        $this->assertSame('0244000111', $mifi->device_phone_number);

        Livewire::test(NetworkList::class)
            ->call('openEdit', $mifi->id)
            ->assertSet('form.device_phone_number', '0244000111')
            ->set('form.device_phone_number', '0200000999')
            ->call('save')
            ->assertHasNoErrors()
            ->call('openCreate')
            ->assertSet('form.device_phone_number', '');

        $this->assertSame('0200000999', $mifi->fresh()->device_phone_number);
    }

    public function test_the_fields_are_validated_under_their_screen_names(): void
    {
        $component = Livewire::test(NetworkList::class)
            ->call('openCreate')
            ->set('form.asset_type', 'MiFi')
            ->set('form.asset_name', 'Long number')
            ->set('form.device_phone_number', str_repeat('1', 31))
            ->call('save');

        $this->assertSame('The phone number field must not be greater than 30 characters.', $component->errors()->first('form.device_phone_number'));

        $component = Livewire::test(PhonesList::class)
            ->call('openCreate')
            ->set('form.asset_type', 'POS')
            ->set('form.asset_name', 'Long place')
            ->set('form.actual_location', str_repeat('a', 256))
            ->call('save');

        $this->assertSame('The actual location field must not be greater than 255 characters.', $component->errors()->first('form.actual_location'));
    }

    public function test_a_value_typed_before_changing_to_another_type_is_neither_stored_nor_validated(): void
    {
        Livewire::test(PhonesList::class)
            ->call('openCreate')
            ->set('form.asset_type', 'POS')
            ->set('form.actual_location', str_repeat('a', 300))
            ->set('form.asset_type', 'SIM')
            ->set('form.asset_name', 'A SIM')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(NetworkList::class)
            ->call('openCreate')
            ->set('form.asset_type', 'MiFi')
            ->set('form.device_phone_number', '0244000111')
            ->set('form.asset_type', 'RT')
            ->set('form.asset_name', 'A router')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull(IctAsset::query()->where('asset_name', 'A SIM')->value('actual_location'));
        $this->assertNull(IctAsset::query()->where('asset_name', 'A router')->value('device_phone_number'));
    }

    // ---------------------------------------------------------------- Server rule

    public function test_the_service_drops_a_value_sent_for_the_wrong_type_and_clears_it_on_a_type_change(): void
    {
        $service = app(AssetRecordService::class);
        $base = ['status' => 'Active', 'region_id' => $this->accra->region_id];

        $phone = $service->save([...$base, 'asset_name' => 'Handset', 'asset_type' => 'Ph', 'serial_number' => 'H-1', 'actual_location' => 'Desk', 'device_phone_number' => '0201111111'], 'phone');
        $this->assertNull($phone->actual_location);
        $this->assertSame('0201111111', $phone->device_phone_number, 'a phone keeps its own device number');

        $switch = $service->save([...$base, 'asset_name' => 'Switch A', 'asset_type' => 'SW', 'device_phone_number' => '0202222222', 'actual_location' => 'Server room'], 'network');
        $this->assertNull($switch->device_phone_number);
        $this->assertSame('Server room', $switch->actual_location);

        $pos = $service->save([...$base, 'asset_name' => 'Till', 'asset_type' => 'POS', 'actual_location' => 'Counter 1'], 'phone');
        $pos = $service->save(['asset_type' => 'SIM'], 'phone', $pos);
        $this->assertNull($pos->actual_location);

        $mifi = $service->save([...$base, 'asset_name' => 'Pocket', 'asset_type' => 'MiFi', 'device_phone_number' => '0203333333'], 'network');
        $mifi = $service->save(['status' => 'Retired'], 'network', $mifi);
        $this->assertSame('0203333333', $mifi->device_phone_number, 'an unrelated save leaves it alone');
        $mifi = $service->save(['asset_type' => 'AP'], 'network', $mifi);
        $this->assertNull($mifi->device_phone_number);

        $laptop = $service->save([...$base, 'asset_name' => 'Lap', 'asset_type' => 'Laptop', 'serial_number' => 'L-1', 'actual_location' => 'Room 4'], 'asset');
        $laptop = $service->save(['asset_type' => 'PC'], 'asset', $laptop);
        $this->assertSame('Room 4', $laptop->actual_location);
    }

    public function test_no_phone_number_reaches_the_audit_log(): void
    {
        $service = app(AssetRecordService::class);

        $mifi = $service->save(['asset_name' => 'Audited MiFi', 'asset_type' => 'MiFi', 'status' => 'Active', 'region_id' => $this->accra->region_id, 'device_phone_number' => '0244777888'], 'network');
        $service->save(['device_phone_number' => '0244777999'], 'network', $mifi);
        $service->save(['asset_name' => 'Audited phone', 'asset_type' => 'Ph', 'status' => 'Active', 'region_id' => $this->accra->region_id, 'imei' => '356938035643809', 'user_phone_number' => '0244555666'], 'phone');

        $logged = AuditLog::query()->get()->toJson();

        $this->assertGreaterThanOrEqual(3, AuditLog::query()->count());

        foreach (['0244777888', '0244777999', '0244555666'] as $number) {
            $this->assertStringNotContainsString($number, $logged);
        }
    }

    // ---------------------------------------------------------------- View, lists, search, export

    public function test_the_view_page_shows_each_field_for_its_own_type_only(): void
    {
        $pos = $this->makeAsset($this->accra, ['asset_type' => 'POS', 'device_category' => 'phone', 'actual_location' => 'Cash office']);
        $sim = $this->makeAsset($this->accra, ['asset_type' => 'SIM', 'device_category' => 'phone']);
        $mifi = $this->makeAsset($this->accra, ['asset_type' => 'MiFi', 'device_category' => 'network', 'device_phone_number' => '0244000222']);
        $router = $this->makeAsset($this->accra, ['asset_type' => 'RT', 'device_category' => 'network']);

        Livewire::test(AssetDetail::class, ['asset' => $pos])->assertSee('Cash office');
        Livewire::test(AssetDetail::class, ['asset' => $sim])->assertDontSee('Physical location');
        Livewire::test(AssetDetail::class, ['asset' => $mifi])->assertSee('Phone number')->assertSee('0244000222');
        Livewire::test(AssetDetail::class, ['asset' => $router])->assertDontSee('Phone number');
    }

    public function test_the_lists_search_show_and_export_both_fields(): void
    {
        $this->makeAsset($this->accra, ['asset_name' => 'Till POS', 'serial_number' => 'T-1', 'asset_type' => 'POS', 'device_category' => 'phone', 'actual_location' => 'Cash office, counter 2']);
        $this->makeAsset($this->accra, ['asset_name' => 'Other POS', 'serial_number' => 'T-2', 'asset_type' => 'POS', 'device_category' => 'phone']);
        $this->makeAsset($this->accra, ['asset_name' => 'Road MiFi', 'serial_number' => 'M-1', 'asset_type' => 'MiFi', 'device_category' => 'network', 'device_phone_number' => '0244000333']);
        $this->makeAsset($this->accra, ['asset_name' => 'Core router', 'serial_number' => 'R-1', 'asset_type' => 'RT', 'device_category' => 'network']);

        $names = fn ($component) => $component->viewData('assets')->getCollection()->pluck('asset_name')->all();

        $this->assertSame(['Till POS'], $names(Livewire::test(PhonesList::class)->assertSee('Cash office, counter 2')->set('search', 'counter 2')));
        $this->assertSame(['Road MiFi'], $names(Livewire::test(NetworkList::class)->assertSee('0244000333')->set('search', '0244000333')));

        $phones = $this->sheet('assets.phones.export.excel', ['cols' => 'actual_location']);
        $this->assertSame(['Device Name', 'Serial Number', 'IMEI', 'Actual Location'], $phones[0]);
        $this->assertContains(['Till POS', 'T-1', null, 'Cash office, counter 2'], $phones);

        $network = $this->sheet('assets.network.export.excel', ['cols' => 'phone_number']);
        $this->assertSame(['Device Name', 'Serial Number', 'Phone Number'], $network[0]);
        $this->assertContains(['Road MiFi', 'M-1', '0244000333'], $network);

        $this->get(route('assets.phones.export.pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('assets.network.export.pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    // ---------------------------------------------------------------- Upload

    public function test_the_upload_accepts_the_new_columns_and_keeps_the_leading_zero(): void
    {
        $this->import('phones', [['asset_name' => 'Imported POS', 'asset_type' => 'POS Terminal', 'location' => 'Accra Central', 'actual_location' => 'Counter 5']]);
        $this->import('network', [['asset_name' => 'Imported MiFi', 'asset_type' => 'MiFi', 'location' => 'Accra Central', 'device_phone_number' => '0244000444']]);

        $this->assertSame('Counter 5', IctAsset::query()->where('asset_name', 'Imported POS')->value('actual_location'));
        $this->assertSame('0244000444', IctAsset::query()->where('asset_name', 'Imported MiFi')->value('device_phone_number'));
        $this->assertStringNotContainsString('0244000444', AuditLog::query()->get()->toJson());
    }

    public function test_the_upload_refuses_a_value_on_the_wrong_type_and_says_which_type_it_is_for(): void
    {
        $this->preview('phones', [['asset_name' => 'A SIM', 'asset_type' => 'SIM Card', 'actual_location' => 'Counter 5']]);
        $errors = session(AssetImportProfile::for('phones')->sessionKey)['errors'];
        $this->assertSame('Actual Location is only for a POS Terminal: leave it empty for a SIM Card.', $errors[0]['message']);
        $this->assertSame('Actual Location', $errors[0]['column']);

        $this->preview('network', [['asset_name' => 'A router', 'asset_type' => 'Router', 'device_phone_number' => '0244000555']]);
        $errors = session(AssetImportProfile::for('network')->sessionKey)['errors'];
        $this->assertSame('Phone Number is only for a MiFi: leave it empty for a Router.', $errors[0]['message']);
        $this->assertSame('Phone Number', $errors[0]['column']);

        $this->assertSame(0, IctAsset::query()->count());
    }

    public function test_a_number_cell_in_the_mifi_phone_number_is_reported(): void
    {
        $this->preview('network', [['asset_name' => 'Typed as number', 'asset_type' => 'MiFi', 'device_phone_number' => 244000666]]);

        $warnings = collect(session(AssetImportProfile::for('network')->sessionKey)['warnings'])->pluck('message')->implode(' ');
        $this->assertStringContainsString('Phone Number was stored as a number', $warnings);
    }

    public function test_a_file_made_before_the_new_columns_still_imports(): void
    {
        $without = fn (string $type, string $column) => array_values(array_diff(array_keys(AssetImportProfile::for($type)->columns), [$column]));

        $this->import('phones', [['asset_name' => 'Old POS file', 'asset_type' => 'POS Terminal']], $without('phones', 'actual_location'));
        $this->import('network', [['asset_name' => 'Old MiFi file', 'asset_type' => 'MiFi']], $without('network', 'device_phone_number'));

        $this->assertSame(2, IctAsset::query()->count());
    }

    // ---------------------------------------------------------------- Helpers

    /** @return list<list<mixed>> */
    protected function sheet(string $route, array $query): array
    {
        $response = $this->get(route($route, $query));
        $response->assertOk();

        return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false, false);
    }

    /** A real .xlsx of the upload's headings; a string is a text cell, an int a number cell. */
    protected function workbook(string $type, array $rows, ?array $keys = null): UploadedFile
    {
        $columns = AssetImportProfile::for($type)->columns;
        $keys ??= array_keys($columns);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();

        foreach ($keys as $c => $key) {
            $sheet->setCellValueExplicit([$c + 1, 1], $columns[$key][0], DataType::TYPE_STRING);

            foreach ($rows as $r => $row) {
                $value = $row[$key] ?? '';
                $sheet->setCellValueExplicit([$c + 1, $r + 2], $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'up').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);

        return new UploadedFile($path, 'upload.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    protected function preview(string $type, array $rows, ?array $keys = null): void
    {
        $base = AssetImportProfile::for($type)->routeBase;

        $this->from(route($base.'.preview'))->post(route($base.'.preview'), ['file' => $this->workbook($type, $rows, $keys)])->assertSessionHasNoErrors();
    }

    protected function import(string $type, array $rows, ?array $keys = null): void
    {
        $profile = AssetImportProfile::for($type);

        $this->preview($type, $rows, $keys);
        $this->assertSame([], session($profile->sessionKey)['errors']);
        $this->from(route($profile->routeBase.'.run'))->post(route($profile->routeBase.'.run'))->assertSessionHasNoErrors();
    }
}
