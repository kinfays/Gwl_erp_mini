<div>
    @php
        $viewer = auth()->user();
        $canCreate = $viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.create');
        $canEdit = $viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.edit');
        $canImport = $canCreate && ($viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.import'));
    @endphp

    <x-ui.page-header title="Phones" description="POS terminals, SIM cards and mobile phones.">
        @if ($canCreate)
            <x-slot:actions>
                @if ($canImport)
                    <a href="{{ route('assets.import.phones') }}" class="btn btn-secondary">
                        <x-ui.icon name="upload" />
                        Upload phones
                    </a>
                @endif
                <button type="button" wire:click="openCreate" class="btn btn-primary">
                    <x-ui.icon name="plus" />
                    Add Phone Device
                </button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    <x-ui.card :padded="false">
        <div class="ui-toolbar" role="search" aria-label="Filter phone devices">
            <div class="ui-input-wrap toolbar-grow">
                <x-ui.icon name="search" class="ui-input-icon" />
                <input type="text" wire:model.live="search" class="form-input ui-input has-icon" placeholder="Search name, serial, IMEI, model, number, location" aria-label="Search phone devices">
            </div>
            <select wire:model.live="status" class="form-input" aria-label="Status">
                <option value="">All statuses</option>
                @foreach ($statusOptions as $option)
                    <option value="{{ $option }}">{{ $option }}</option>
                @endforeach
            </select>
            <x-ui.multi-select label="Device type" all-label="All types" :options="$assetTypes" :selected="$selectedTypes" toggle="toggleAssetType" clear="clearAssetTypes" />
            <x-ui.multi-select label="Model" all-label="All models" :options="$modelOptions" :selected="$selectedModels" toggle="toggleModel" clear="clearModels" select="selectAllModels" />
            <x-ui.multi-select label="District" all-label="All districts" :options="$districtOptions" :selected="$selectedDistricts" toggle="toggleDistrict" clear="clearDistricts" select="selectAllDistricts" />
            <select wire:model.live="perPage" class="form-input" aria-label="Rows per page">
                <option value="15">15 per page</option>
                <option value="30">30 per page</option>
                <option value="50">50 per page</option>
            </select>
            @if ($canExport)
                <a href="{{ route('assets.phones.export.excel', $exportParams) }}" class="btn btn-secondary btn-icon" title="Export Excel" aria-label="Export Excel">
                    <x-ui.file-icon type="excel" />
                </a>
                <a href="{{ route('assets.phones.export.pdf', $exportParams) }}" class="btn btn-secondary btn-icon" title="Export PDF" aria-label="Export PDF">
                    <x-ui.file-icon type="pdf" />
                </a>
            @endif
            <p class="pager-total" role="status">
                <b>{{ number_format($assets->total()) }}</b> {{ $assets->total() === 1 ? 'device' : 'devices' }}
                {{ $filtersActive ? 'match your filters' : 'in total' }}
            </p>
        </div>

        <x-assets.filter-chips :chips="$analyticsChips" />

        <div class="ui-loading-host">
            <x-ui.table label="Phone devices" pin-first>
                <x-slot:head>
                    <tr>
                        <th>Device</th>
                        @if (in_array('type_model', $visibleColumns))
                            <th>Type / Model</th>
                        @endif
                        @if (in_array('numbers', $visibleColumns))
                            <th>Numbers</th>
                        @endif
                        @if (in_array('assigned_to', $visibleColumns))
                            <th>Assigned To</th>
                        @endif
                        @if (in_array('actual_location', $visibleColumns))
                            <th>Actual Location</th>
                        @endif
                        @if (in_array('status', $visibleColumns))
                            <th>Status</th>
                        @endif
                        <th class="actions">
                            <div class="ui-th-actions">
                                <span>Action</span>
                                <x-ui.column-picker :columns="$columnManifest" :visible="$visibleColumns" :mode="$columnMode" />
                            </div>
                        </th>
                    </tr>
                </x-slot:head>

                @forelse ($assets as $asset)
                    <tr wire:key="phone-{{ $asset->id }}">
                        <td>
                            <span class="ui-cell-stack">
                                <a href="{{ route('assets.show', $asset) }}" class="ui-person-name">{{ $asset->asset_name }}</a>
                                <span class="ui-person-sub mono">
                                    {{ $asset->serial_number ?: 'No serial' }}
                                    @if ($asset->imei)
                                        · IMEI {{ $asset->imei }}
                                    @endif
                                </span>
                            </span>
                        </td>
                        @if (in_array('type_model', $visibleColumns))
                            <td>
                            <span class="ui-cell-stack">
                                <span>{{ $assetTypes[$asset->asset_type] ?? $asset->asset_type }}</span>
                                <span class="ui-person-sub">{{ $asset->assetModel?->name ?: 'No model' }}</span>
                            </span>
                        </td>
                        @endif
                        @if (in_array('numbers', $visibleColumns))
                            <td>
                            <span class="ui-cell-stack">
                                <span class="mono">{{ $asset->device_phone_number ?: 'No device number' }}</span>
                                <span class="ui-person-sub">User: {{ $asset->user_phone_number ?: 'n/a' }}</span>
                            </span>
                        </td>
                        @endif
                        @if (in_array('assigned_to', $visibleColumns))
                            <td @class(['nowrap', 'cell-muted' => ! $asset->assignedTo && ! $asset->is_general_use])><x-assets.assignee :asset="$asset" /></td>
                        @endif
                        @if (in_array('actual_location', $visibleColumns))
                            @php($place = \App\Models\IctAsset::phoneHasActualLocation($asset->device_category, $asset->asset_type) ? $asset->actual_location : null)
                            <td @class(['cell-muted' => ! $place])>{{ $place ?: '—' }}</td>
                        @endif
                        @if (in_array('status', $visibleColumns))
                            <td>
                            <span class="ui-cell-stack">
                                <x-ui.status-pill domain="asset" :status="$asset->status" />
                                @if ($mdmLinks && $asset->mdmDevice && ! $asset->mdmDevice->isDeleted() && (! $regionLimited || (int) $asset->region_id === (int) $ownRegionId))
                                    <a href="{{ route('assets.mdm.devices.show', $asset->mdmDevice->id) }}" class="ui-person-sub" title="Open the MDM record">
                                        MDM · {{ $asset->mdmDevice->is_lost ? 'Lost mode' : ($asset->mdmDevice->needs_review ? 'Needs review' : ($asset->mdmDevice->policy_compliant === false ? 'Non-compliant' : 'Managed')) }}
                                    </a>
                                @endif
                            </span>
                        </td>
                        @endif
                        <td class="actions">
                            @php($inWriteScope = ! $regionLimited || (int) $asset->region_id === (int) $ownRegionId)
                            <a href="{{ route('assets.show', $asset) }}" class="btn btn-ghost btn-sm btn-icon" title="View" aria-label="View {{ $asset->asset_name }}">
                                <x-ui.icon name="eye" />
                            </a>
                            @if ($canEdit && $inWriteScope)
                                <button type="button" wire:click="openEdit({{ $asset->id }})" class="btn btn-ghost btn-sm btn-icon" title="Edit" aria-label="Edit {{ $asset->asset_name }}">
                                    <x-ui.icon name="pencil" />
                                </button>
                            @endif
                            @if ($canDelete && $inWriteScope)
                                <button type="button" wire:click="confirmDelete({{ $asset->id }})" class="btn btn-ghost btn-sm btn-icon" title="Delete" aria-label="Delete {{ $asset->asset_name }}">
                                    <x-ui.icon name="trash-2" />
                                </button>
                            @endif
                            @unless ($inWriteScope && ($canEdit || $canDelete))
                                <span class="ui-hint">Read only</span>
                            @endunless
                        </td>
                    </tr>
                @empty
                    <x-ui.empty-row :colspan="count($visibleColumns)" icon="smartphone" title="No phone devices found for your filters." description="Try a different search or clear the filters." />
                @endforelse

                <x-slot:footer>
                    <p class="pager-summary">
                        Showing {{ $assets->firstItem() ?? 0 }} - {{ $assets->lastItem() ?? 0 }} of {{ $assets->total() }} devices
                    </p>
                    <div>{{ $assets->links() }}</div>
                </x-slot:footer>
            </x-ui.table>

            <div wire:loading.delay class="table-skeleton">
                <span class="skeleton-line"></span>
                <span class="skeleton-line"></span>
                <span class="skeleton-line short"></span>
                <x-loading.drop-fill class="wl-veil-drop" label="Loading" />
            </div>
        </div>
    </x-ui.card>

    @if ($showForm)
        <x-ui.modal :title="$editingAssetId ? 'Edit Phone Device' : 'Add Phone Device'" close="closeForm()" size="lg" icon="smartphone">
            <div class="ui-form-grid">
                <x-ui.input label="Asset Name" wire:model.defer="form.asset_name" />
                <x-ui.select label="Type" wire:model.live="form.asset_type">
                    <option value="">Select type</option>
                    @foreach ($assetTypes as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>

                <x-ui.input label="Serial Number" wire:model.defer="form.serial_number" class="mono" :hint="($form['asset_type'] ?? '') === \App\Services\Assets\AssetRecordService::PHONE_IDENTITY_TYPE ? 'A phone needs a serial number or an IMEI.' : null" />
                <div>
                    <x-assets.model-select :models="$models" />
                    <x-assets.add-model-button :can="$canAddModel" :open="$showNewModel" />
                </div>
                <x-assets.add-model-panel :can="$canAddModel" :open="$showNewModel" :asset-type="$form['asset_type']" :types="$assetTypes" :manufacturers="$newModelManufacturers" />

                <x-ui.input label="IMEI" wire:model.defer="form.imei" class="mono" inputmode="numeric" />
                <div class="field-check">
                    <x-ui.checkbox label="General use (not assigned to a person)" description="Shared by several people, for example a shared POS terminal" wire:model.live="form.is_general_use" id="f-form-is-general-use" />
                </div>
                @unless ($form['is_general_use'])
                    <x-form.searchable-select
                        label="Assigned To"
                        model="form.assigned_to_employee_id"
                        search="searchEmployees"
                        :initial-label="$assignedToLabel"
                        placeholder="Unassigned: search by name or staff ID"
                        :live="true"
                    />
                @endunless

                <x-ui.input label="Previous Assigned" id="f-previous-assigned" :value="$previousAssignedLabel ?: 'None'" disabled :error="false" />
                <x-assets.assignment-change :show="$askAssignmentChange" />
                <x-ui.select label="Status" wire:model.defer="form.status">
                    @foreach ($statusOptions as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </x-ui.select>

                <x-ui.select label="Location (District)" wire:model.defer="form.district_id" :hint="$locationHint">
                    <option value="">Select location</option>
                    @foreach ($formDistricts as $district)
                        <option value="{{ $district->id }}">{{ $district->district_name }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.input label="User Phone Number" type="tel" wire:model.defer="form.user_phone_number" />

                <x-assets.actor-region :region="$actorRegion" />
                <x-ui.input label="Device Phone Number" type="tel" wire:model.defer="form.device_phone_number" />
                @if (\App\Models\IctAsset::phoneHasActualLocation('phone', $form['asset_type'] ?? null))
                    <x-ui.input label="Actual Location" wire:model.defer="form.actual_location" placeholder="e.g. Cash office, counter 2" />
                @endif
                <x-ui.input label="Date" type="date" wire:model.defer="form.purchased_at" hint="Date the phone was purchased or received." />
                <div class="span-2">
                    <x-ui.textarea label="Status reason" wire:model.defer="form.status_reason" rows="2" hint="Required when the status is Damaged (e.g. faulty power button)." />
                </div>

                <x-assets.history :transfers="$history" :editing="(bool) $editingAssetId" />
            </div>

            <x-slot:footer>
                <button type="button" wire:click="closeForm" class="btn btn-secondary">Cancel</button>
                <button type="button" wire:click="save" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">
                    {{ $editingAssetId ? 'Update Device' : 'Create Device' }}
                </button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    @if ($mdmPromptDevice)
        @if ($mdmPromptAction === 'start')
            <x-ui.modal title="Start Lost Mode on this phone?" description="This phone is managed by MDM. Lost Mode locks it and shows a message." close="dismissMdmPrompt()" icon="map-pin" tone="danger">
                <x-assets.mdm-identity :device="$mdmPromptDevice" />
                <div class="ui-form-grid">
                    <div class="span-2"><x-ui.textarea label="Message shown on the phone" wire:model="mdmPromptMessage" rows="3" /></div>
                    <div class="span-2"><x-ui.input label="Phone number to call" type="tel" wire:model="mdmPromptPhone" /></div>
                </div>
                @error('message') <p class="ui-error">{{ $message }}</p> @enderror
                @error('command') <p class="ui-error">{{ $message }}</p> @enderror
                <x-slot:footer>
                    <button type="button" wire:click="dismissMdmPrompt" class="btn btn-secondary">Not now</button>
                    <button type="button" wire:click="confirmMdmPrompt" class="btn btn-danger-solid" wire:loading.attr="disabled" wire:target="confirmMdmPrompt">Start Lost Mode</button>
                </x-slot:footer>
            </x-ui.modal>
        @else
            <x-ui.modal title="Stop Lost Mode on this phone?" description="The phone is back. Stop Lost Mode so it can be used again." close="dismissMdmPrompt()" icon="circle-check">
                <x-assets.mdm-identity :device="$mdmPromptDevice" />
                @error('command') <p class="ui-error">{{ $message }}</p> @enderror
                <x-slot:footer>
                    <button type="button" wire:click="dismissMdmPrompt" class="btn btn-secondary">Not now</button>
                    <button type="button" wire:click="confirmMdmPrompt" class="btn btn-primary" wire:loading.attr="disabled" wire:target="confirmMdmPrompt">Stop Lost Mode</button>
                </x-slot:footer>
            </x-ui.modal>
        @endif
    @endif

    @if ($deletingAssetId)
        <x-assets.delete-modal :name="$deletingName" />
    @endif
</div>
