<?php

namespace Tests\Feature\Validation;

use App\Livewire\Assets\AssetsList;
use App\Livewire\Assets\NetworkList;
use App\Livewire\Assets\PhonesList;
use App\Models\Department;
use App\Models\District;
use App\Models\Employee;
use App\Models\IctAsset;
use App\Models\JobTitle;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AssetsRolePermissionSeeder;
use Database\Seeders\ModuleAccessSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** The device forms, submitted empty, read like their own screens. */
class DeviceFormMessagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class, ModuleAccessSeeder::class, AssetsRolePermissionSeeder::class]);
        $this->actingAs($this->superAdmin());
    }

    public function test_the_empty_asset_form_names_its_fields_as_the_screen_does(): void
    {
        $form = Livewire::test(AssetsList::class)->call('openCreate')->set('form.status', '')->call('save');

        $this->assertMessages([
            'form.asset_name' => 'The asset name field is required.',
            'form.serial_number' => 'The serial number field is required.',
            'form.asset_type' => 'The asset type field is required.',
            'form.ict_asset_model_id' => 'The model field is required.',
            'form.status' => 'The status field is required.',
            'form.department_id' => 'The department field is required.',
            'form.district_id' => 'The location field is required.',
        ], $form);
    }

    public function test_the_empty_phone_form_names_its_fields_as_the_screen_does(): void
    {
        $form = Livewire::test(PhonesList::class)->call('openCreate')->set('form.status', '')->call('save');

        $this->assertMessages([
            'form.asset_name' => 'The asset name field is required.',
            'form.asset_type' => 'The type field is required.',
            'form.status' => 'The status field is required.',
        ], $form);
    }

    public function test_the_empty_network_form_names_its_fields_as_the_screen_does(): void
    {
        $form = Livewire::test(NetworkList::class)->call('openCreate')->set('form.status', '')->call('save');

        $this->assertMessages([
            'form.asset_name' => 'The asset name field is required.',
            'form.asset_type' => 'The device type field is required.',
            'form.status' => 'The status field is required.',
        ], $form);
    }

    public function test_a_damaged_device_without_a_reason_says_what_to_do_on_all_three_forms(): void
    {
        foreach ([AssetsList::class, PhonesList::class, NetworkList::class] as $screen) {
            $form = Livewire::test($screen)->call('openCreate')->set('form.status', IctAsset::STATUS_DAMAGED)->call('save');

            $this->assertSame('Give a reason when the status is Damaged.', $form->errors()->first('form.status_reason'), $screen);
            $this->assertReadable($form);
        }
    }

    public function test_a_choice_that_is_not_on_the_list_asks_for_one_that_is(): void
    {
        foreach ([AssetsList::class, PhonesList::class, NetworkList::class] as $screen) {
            $form = Livewire::test($screen)->call('openCreate')
                ->set('form.asset_type', 'nonsense')
                ->set('form.ict_asset_model_id', 999999)
                ->call('save');

            $this->assertSame('Choose a type from the list.', $form->errors()->first('form.asset_type'), $screen);
            $this->assertSame('Choose a model from the list.', $form->errors()->first('form.ict_asset_model_id'), $screen);
        }
    }

    /** @param array<string, string> $expected */
    private function assertMessages(array $expected, Testable $form): void
    {
        foreach ($expected as $field => $message) {
            $this->assertSame($message, $form->errors()->first($field), $field);
        }

        $this->assertReadable($form);
    }

    private function assertReadable(Testable $form): void
    {
        $this->assertNotEmpty($form->errors()->all());

        foreach ($form->errors()->all() as $message) {
            $this->assertDoesNotMatchRegularExpression('/form\.|_|\bids?\b/', $message);
        }
    }

    /** The region comes from the actor's employee record, so the super admin needs one. */
    private function superAdmin(): User
    {
        $region = Region::query()->create(['region_name' => 'Greater Accra']);
        $district = District::query()->create(['district_name' => 'Accra Central District', 'region_id' => $region->id]);

        $user = User::query()->create([
            'staff_id' => 'SA001',
            'full_name' => 'Super Admin',
            'email' => 'sa001@example.com',
            'password' => Hash::make('password'),
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $user->roles()->attach(Role::query()->where('name', 'super_admin')->firstOrFail());

        Employee::query()->create([
            'staff_id' => 'SA001',
            'full_name' => 'Super Admin',
            'gender' => 'Male',
            'category' => 'Senior Staff',
            'email' => 'sa001@example.com',
            'job_title_id' => JobTitle::query()->create(['job_title_name' => 'Officer'])->id,
            'department_id' => Department::query()->create(['department_name' => 'Administration'])->id,
            'region_id' => $region->id,
            'district_id' => $district->id,
            'location_type' => 'District',
            'date_of_birth' => '1990-01-01',
            'date_joined' => '2026-01-01',
            'present_appointment' => '2026-01-01',
            'is_active' => true,
        ]);

        return $user;
    }
}
