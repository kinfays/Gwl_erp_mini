<?php

namespace App\Livewire\Assets;

use App\Livewire\Assets\Concerns\AsksAssignmentChangeReason;
use App\Livewire\Assets\Concerns\CreatesModelInline;
use App\Livewire\Assets\Concerns\DeletesAssets;
use App\Livewire\Assets\Concerns\ExportsAssetLists;
use App\Livewire\Assets\Concerns\FiltersByAnalytics;
use App\Livewire\Assets\Concerns\FiltersByAssetTypes;
use App\Livewire\Assets\Concerns\FiltersByLocationAndModel;
use App\Livewire\Assets\Concerns\NamesDeviceFields;
use App\Livewire\Assets\Concerns\PrefillsLocationFromAssignee;
use App\Livewire\Assets\Concerns\ResetsModelOnTypeChange;
use App\Livewire\Assets\Concerns\ScopesAssetsByActor;
use App\Livewire\Assets\Concerns\SearchesEmployeePicker;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Livewire\Concerns\HasSelectableColumns;
use App\Models\District;
use App\Models\Employee;
use App\Models\IctAsset;
use App\Rules\UniqueAssetName;
use App\Models\IctAssetModel;
use App\Models\MdmDevice;
use App\Models\MdmDeviceCommand;
use App\Services\Assets\AssetListColumns;
use App\Services\Assets\AssetListQuery;
use App\Services\Assets\AssetRecordService;
use App\Services\Assets\Mdm\CommandService;
use App\Services\Assets\Mdm\MdmAccessGuard;
use App\Services\Assets\Mdm\MdmSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class PhonesList extends Component
{
    use AsksAssignmentChangeReason;
    use CreatesModelInline;
    use DeletesAssets;
    use EnforcesModuleAccess;
    use ExportsAssetLists;
    use FiltersByAnalytics;
    use FiltersByAssetTypes;
    use FiltersByLocationAndModel;
    use NamesDeviceFields;
    use HasSelectableColumns;
    use PrefillsLocationFromAssignee;
    use ResetsModelOnTypeChange;
    use ScopesAssetsByActor;
    use SearchesEmployeePicker;
    use WithPagination;

    public const CATEGORY = IctAsset::DEVICE_CATEGORY_PHONE;

    /** Bound to ?q= so summary pages can link straight to one device. */
    #[Url(as: 'q', except: '')]
    public string $search = '';

    public string $status = '';

    public int $perPage = 15;

    public bool $showForm = false;

    public ?int $editingAssetId = null;

    /** Set once a save was attempted, so the serial/IMEI message then tracks the form live (see refreshIdentityErrors()). */
    public bool $identityChecked = false;

    public ?string $previousAssignedLabel = null;

    /**
     * Set when a status change on an enrolled phone should offer Lost Mode ('start') or Stop Lost Mode ('stop').
     * Locked and re-resolved through MdmAccessGuard when confirmed, so the client cannot aim it at another phone.
     */
    #[Locked]
    public ?int $mdmPromptDeviceId = null;

    #[Locked]
    public ?string $mdmPromptAction = null;

    /** Editable on the Lost Mode offer; start out as the configured defaults. */
    public string $mdmPromptMessage = '';

    public string $mdmPromptPhone = '';

    /**
     * form.region_id is display-only. It has no validation rule, so it never
     * reaches save(), which always stamps the actor's own region instead.
     */
    public array $form = [
        'asset_name' => '',
        'serial_number' => '',
        'asset_type' => '',
        'imei' => '',
        'ict_asset_model_id' => null,
        'status' => 'Active',
        'status_reason' => '',
        'assigned_to_employee_id' => null,
        'is_general_use' => false,
        'region_id' => null,
        'district_id' => null,
        'user_phone_number' => '',
        'device_phone_number' => '',
        'actual_location' => '',
        'purchased_at' => null,
    ];

    public function mount(): void
    {
        $this->enforceLivewireModule('assets');

        $this->form['region_id'] = $this->actorRegionId();
    }

    public function updating($name): void
    {
        if (in_array($name, ['search', 'status', 'assetType', 'perPage', ...$this->locationModelFilterProperties(), ...$this->analyticsFilterProperties()], true)) {
            $this->resetPage();
        }
    }

    public function openCreate(): void
    {
        $this->authorizeAction('assets.create');

        $this->editingAssetId = null;
        $this->showForm = true;
        $this->resetForm();
    }

    public function openEdit(int $assetId): void
    {
        $this->authorizeAction('assets.edit');

        $asset = $this->scopeAssetsForActor(IctAsset::query())
            ->where('device_category', self::CATEGORY)
            ->with('previousAssignment.employee')
            ->findOrFail($assetId);

        $this->editingAssetId = $asset->id;
        $this->showForm = true;
        $this->identityChecked = false;
        $this->locationHint = null;
        $this->resetErrorBag();
        // Read-only: derived from the assignment history, never typed in or stored on the asset.
        $this->previousAssignedLabel = $asset->previousHolder()?->full_name;
        $this->rememberOriginalAssignee($asset->assigned_to_employee_id);
        $this->form = [
            'asset_name' => (string) $asset->asset_name,
            'serial_number' => (string) $asset->serial_number,
            'asset_type' => (string) $asset->asset_type,
            'imei' => (string) $asset->imei,
            'ict_asset_model_id' => $asset->ict_asset_model_id,
            'status' => (string) $asset->status,
            'status_reason' => (string) $asset->status_reason,
            'assigned_to_employee_id' => $asset->assigned_to_employee_id,
            'is_general_use' => (bool) $asset->is_general_use,
            'region_id' => $this->actorRegionId(),
            'district_id' => $asset->district_id,
            'user_phone_number' => (string) $asset->user_phone_number,
            'device_phone_number' => (string) $asset->device_phone_number,
            'actual_location' => (string) $asset->actual_location,
            'purchased_at' => $asset->purchased_at?->toDateString(),
        ];
    }

    /** Read-only transfer history for the asset being edited; limited to assets the actor can view. */
    protected function historyFor(int $assetId)
    {
        $asset = $this->scopeAssetsForViewing(IctAsset::query())
            ->where('device_category', self::CATEGORY)
            ->find($assetId);

        return $asset
            ? $asset->transfers()->with(['asset', 'fromEmployee', 'toEmployee', 'fromDistrict', 'toDistrict', 'relatedAsset'])->limit(50)->get()
            : collect();
    }

    /** POS terminals are general use: choosing that type on a new device with no holder ticks the box (it can be unticked). */
    public function updatedForm($value, $key): void
    {
        if (in_array($key, ['asset_type', 'serial_number', 'imei'], true)) {
            $this->refreshIdentityErrors();
        }

        // An explicit pick of a person suggests their district as the Location (still editable); see the trait.
        if ($key === 'assigned_to_employee_id') {
            $this->prefillLocationFromAssignee($value);
        }

        if ($key === 'asset_type' && $value === 'POS' && ! $this->editingAssetId && blank($this->form['assigned_to_employee_id'] ?? null)) {
            $this->form['is_general_use'] = true;
        }
    }

    /**
     * "A phone needs a serial number or an IMEI" follows the form as it changes (the type moving to or from phone, a
     * value typed or cleared), once the person has tried to save. The service still enforces it on save.
     */
    protected function refreshIdentityErrors(): void
    {
        if (! $this->identityChecked) {
            return;
        }

        $this->resetErrorBag(['form.serial_number', 'form.imei']);

        if (AssetRecordService::phoneIdentityMissing($this->form['asset_type'] ?? null, $this->form['serial_number'] ?? null, $this->form['imei'] ?? null)) {
            $this->addError('form.serial_number', AssetRecordService::PHONE_IDENTITY_MESSAGE);
            $this->addError('form.imei', AssetRecordService::PHONE_IDENTITY_MESSAGE);
        }
    }

    /** Ticking "General use" drops the holder, like the pool-car checkbox on vehicles. */
    public function updatedFormIsGeneralUse($value): void
    {
        if ($value) {
            $this->form['assigned_to_employee_id'] = null;
        }
    }

    public function closeForm(): void
    {
        $this->showForm = false;
        $this->editingAssetId = null;
        $this->closeNewModel();
        $this->resetForm();
    }

    /**
     * Options for the "Assigned To" picker, 20 at most, matched on name or staff ID. Renderless: no page re-render per
     * keystroke. The save still validates the posted id as it always did.
     *
     * @return array<int, array{value: int, label: string, description: string}>
     */
    #[Renderless]
    public function searchEmployees(string $term = ''): array
    {
        $this->authorizeAction($this->editingAssetId ? 'assets.edit' : 'assets.create');

        return $this->employeeSearchOptions($term);
    }

    public function save(): void
    {
        $permission = $this->editingAssetId ? 'assets.edit' : 'assets.create';
        $this->authorizeAction($permission);

        $regionId = $this->requireActorRegionId();

        $this->identityChecked = true;

        // A hidden field is not validated: text typed before the type was changed is simply gone.
        if (! IctAsset::phoneHasActualLocation(self::CATEGORY, $this->form['asset_type'] ?? null)) {
            $this->form['actual_location'] = '';
        }

        $validated = $this->validate($this->rules())['form'];
        $validated['region_id'] = $regionId;

        // Ignore any assignee sent for a general-use phone before anything is derived from it.
        if ($validated['is_general_use'] ?? false) {
            $validated['assigned_to_employee_id'] = null;
        }

        if (empty($validated['district_id']) && ! empty($validated['assigned_to_employee_id'])) {
            $validated['district_id'] = $this->assigneeDistrictWithinRegion((int) $validated['assigned_to_employee_id'], $regionId);
        }

        $existing = $this->editingAssetId
            ? $this->scopeAssetsForActor(IctAsset::query())->where('device_category', self::CATEGORY)->findOrFail($this->editingAssetId)
            : null;

        $previousStatus = $existing?->status;

        $asset = app(AssetRecordService::class)->save($validated, self::CATEGORY, $existing, $this->assignmentChangeAnswer());

        $this->dispatch('toast', type: 'success', message: $existing ? 'Phone device updated successfully.' : 'Phone device created successfully.');
        $this->closeForm();
        $this->offerMdmLostMode($previousStatus, $asset);
    }

    /**
     * Marking an enrolled phone Lost offers to start Lost Mode; recovering it offers to stop it. Only an offer:
     * nothing is sent until the user confirms in the modal, and it never wipes.
     */
    protected function offerMdmLostMode(?string $previousStatus, IctAsset $asset): void
    {
        $this->mdmPromptDeviceId = null;
        $this->mdmPromptAction = null;

        if (! config('gwl.mdm_enabled') || ! $this->canUseMdmCommands()) {
            return;
        }

        $device = MdmDevice::query()->notDeleted()->where('ict_asset_id', $asset->id)->first();

        if (! $device || $device->needs_review) {
            return;
        }

        $nowLost = $asset->status === IctAsset::STATUS_LOST;
        $wasLost = $previousStatus === IctAsset::STATUS_LOST;

        if ($nowLost && ! $wasLost && ! $device->is_lost) {
            $defaults = app(MdmSettings::class)->lostModeDefaults();

            $this->mdmPromptDeviceId = $device->id;
            $this->mdmPromptAction = 'start';
            $this->mdmPromptMessage = (string) $defaults['message'];
            $this->mdmPromptPhone = (string) $defaults['phone'];
        } elseif ($wasLost && ! $nowLost && $device->is_lost) {
            $this->mdmPromptDeviceId = $device->id;
            $this->mdmPromptAction = 'stop';
        }
    }

    public function confirmMdmPrompt(): void
    {
        $action = $this->mdmPromptAction;

        abort_unless(config('gwl.mdm_enabled') && $this->mdmPromptDeviceId && in_array($action, ['start', 'stop'], true), 404);

        $device = app(MdmAccessGuard::class)->deviceOrFail($this->actor(), $this->mdmPromptDeviceId);

        try {
            app(CommandService::class)->request(
                $this->actor(),
                $device,
                $action === 'start' ? MdmDeviceCommand::TYPE_START_LOST_MODE : MdmDeviceCommand::TYPE_STOP_LOST_MODE,
                $action === 'start' ? ['message' => $this->mdmPromptMessage, 'phone' => $this->mdmPromptPhone] : [],
            );
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        $this->dismissMdmPrompt();
        $this->dispatch('toast', type: 'success', message: $action === 'start' ? 'Lost Mode queued.' : 'Stop Lost Mode queued.');
    }

    public function dismissMdmPrompt(): void
    {
        $this->mdmPromptDeviceId = null;
        $this->mdmPromptAction = null;
        $this->resetErrorBag('command');
    }

    protected function canUseMdmCommands(): bool
    {
        return app(MdmAccessGuard::class)->has($this->actor(), 'assets.mdm_command');
    }

    /**
     * Location still defaults to the assignee's district, but only when that
     * district sits inside the actor's region — region is locked to the actor,
     * so an out-of-region district would contradict it.
     */
    protected function assigneeDistrictWithinRegion(int $employeeId, int $regionId): ?int
    {
        $districtId = Employee::query()->whereKey($employeeId)->value('district_id');

        return $districtId && District::query()->whereKey($districtId)->where('region_id', $regionId)->exists()
            ? (int) $districtId
            : null;
    }

    protected function rules(): array
    {
        return [
            'form.asset_name' => ['required', 'string', 'max:255', new UniqueAssetName($this->editingAssetId)],
            'form.serial_number' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('ict_assets', 'serial_number')->ignore($this->editingAssetId),
            ],
            'form.asset_type' => ['required', Rule::in(array_keys(IctAsset::ASSET_TYPES[self::CATEGORY]))],
            'form.imei' => ['nullable', 'string', 'max:50'],
            'form.ict_asset_model_id' => ['nullable', 'integer', 'exists:ict_asset_models,id'],
            'form.status' => ['required', 'string', 'max:120'],
            'form.status_reason' => [Rule::requiredIf(fn () => ($this->form['status'] ?? null) === IctAsset::STATUS_DAMAGED), 'nullable', 'string', 'max:1000'],
            'form.is_general_use' => ['boolean'],
            // A general-use phone (a shared POS terminal, say) has no holder: any assignee sent is ignored.
            'form.assigned_to_employee_id' => ($this->form['is_general_use'] ?? false)
                ? ['nullable']
                : ['nullable', 'integer', 'exists:employees,id'],
            'form.district_id' => ['nullable', 'integer', $this->actorRegionDistrictRule()],
            'form.user_phone_number' => ['nullable', 'string', 'max:30'],
            'form.device_phone_number' => ['nullable', 'string', 'max:30'],
            'form.actual_location' => ['nullable', 'string', 'max:255'],
            'form.purchased_at' => ['nullable', 'date'],
            ...$this->assignmentChangeRules(),
        ];
    }

    protected function messages(): array
    {
        return [
            ...$this->deviceFieldMessages(),
            'form.district_id.exists' => 'The selected location is not in your region.',
            ...$this->assignmentChangeMessages(),
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            ...$this->deviceFieldNames(),
            'form.imei' => 'IMEI',
            'form.user_phone_number' => 'user phone number',
            'form.device_phone_number' => 'device phone number',
        ];
    }

    protected function authorizeAction(string $permission): void
    {
        $user = $this->actor();

        if (! $user->hasRoles('super_admin') && ! $user->hasPermission($permission)) {
            abort(403, 'You do not have permission to perform this action.');
        }
    }

    protected function resetForm(): void
    {
        $this->previousAssignedLabel = null;
        $this->locationHint = null;
        $this->identityChecked = false;
        $this->forgetOriginalAssignee();
        $this->form = [
            'asset_name' => '',
            'serial_number' => '',
            'asset_type' => '',
            'imei' => '',
            'ict_asset_model_id' => null,
            'status' => 'Active',
            'status_reason' => '',
            'assigned_to_employee_id' => null,
            'is_general_use' => false,
            'region_id' => $this->actorRegionId(),
            'district_id' => null,
            'user_phone_number' => '',
            'device_phone_number' => '',
            'actual_location' => '',
            'purchased_at' => null,
        ];
    }

    protected function columnManifest(): array
    {
        return AssetListColumns::manifest(AssetListColumns::PHONES);
    }

    /** The list's filters, named as AssetListQuery (and the export links) name them. */
    protected function listFilters(): array
    {
        return [
            'search' => $this->search,
            'status' => $this->status,
            'type' => $this->assetType,
            ...$this->locationModelFilterValues(),
            ...$this->analyticsFilterValues(),
        ];
    }

    public function render()
    {
        $assets = $this->scopeAssetsForViewing(
            IctAsset::query()->with(['assetModel', 'assignedTo', 'district', 'region', 'mdmDevice'])
        )
            ->tap(fn ($query) => app(AssetListQuery::class)->assets($query, self::CATEGORY, $this->listFilters()))
            ->latest()
            ->paginate($this->perPage);

        $models = IctAssetModel::query()
            ->with('manufacturer')
            ->where('is_active', true)
            ->when($this->form['asset_type'], fn ($query) => $query->where('category', $this->form['asset_type']))
            ->orderBy('name')
            ->get();

        $mdmEnabled = (bool) config('gwl.mdm_enabled');

        return view('livewire.assets.phones-list', [
            'analyticsChips' => $this->analyticsFilterChips(),
            ...$this->columnViewData(),
            ...$this->exportViewData('assets.export_inventory'),
            'history' => $this->editingAssetId ? $this->historyFor($this->editingAssetId) : collect(),
            ...$this->locationModelViewData(),
            ...$this->deleteViewData(),
            'mdmLinks' => $mdmEnabled && app(MdmAccessGuard::class)->has($this->actor(), 'assets.mdm_view'),
            'mdmPromptDevice' => $mdmEnabled && $this->mdmPromptDeviceId
                ? app(MdmAccessGuard::class)->devices($this->actor())->with('asset.assignedTo')->find($this->mdmPromptDeviceId)
                : null,
            'assets' => $assets,
            'assetTypes' => IctAsset::ASSET_TYPES[self::CATEGORY],
            'selectedTypes' => $this->selectedAssetTypes(),
            'statusOptions' => IctAsset::STATUSES,
            'formDistricts' => $this->actorRegionDistricts(),
            'actorRegion' => $this->actorRegion(),
            ...$this->regionViewData(),
            'models' => $models,
            'assignedToLabel' => $this->showForm ? $this->employeeLabel($this->form['assigned_to_employee_id'] ?? null) : '',
            ...$this->addModelViewData(),
            ...$this->assignmentChangeViewData(),
        ]);
    }
}
