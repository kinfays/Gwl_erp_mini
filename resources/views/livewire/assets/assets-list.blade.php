<div>
    @php
        $viewer = auth()->user();
        $canCreate = $viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.create');
        $canEdit = $viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.edit');
        $canImport = $canCreate && ($viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.import'));
    @endphp

    <x-ui.page-header title="Assets" description="Computers, laptops, printers, photocopiers, all-in-ones and servers.">
        @if ($canCreate)
            <x-slot:actions>
                @if ($canImport)
                    <a href="{{ route('assets.import') }}" class="btn btn-secondary">
                        <x-ui.icon name="upload" />
                        Upload assets
                    </a>
                @endif
                <button type="button" wire:click="openCreate" class="btn btn-primary">
                    <x-ui.icon name="plus" />
                    Add Asset
                </button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    <x-ui.card :padded="false">
        <div class="ui-toolbar" role="search" aria-label="Filter assets">
            <div class="ui-input-wrap toolbar-grow">
                <x-ui.icon name="search" class="ui-input-icon" />
                <input type="text" wire:model.live="search" class="form-input ui-input has-icon" placeholder="Search name, serial, model, assignee" aria-label="Search assets">
            </div>
            <select wire:model.live="status" class="form-input" aria-label="Status">
                <option value="">All statuses</option>
                @foreach ($statusOptions as $option)
                    <option value="{{ $option }}">{{ $option }}</option>
                @endforeach
            </select>
            <x-ui.multi-select label="Asset type" all-label="All types" :options="$assetTypes" :selected="$selectedTypes" toggle="toggleAssetType" clear="clearAssetTypes" />
            <x-ui.multi-select label="Model" all-label="All models" :options="$modelOptions" :selected="$selectedModels" toggle="toggleModel" clear="clearModels" select="selectAllModels" />
            <x-ui.multi-select label="District" all-label="All districts" :options="$districtOptions" :selected="$selectedDistricts" toggle="toggleDistrict" clear="clearDistricts" select="selectAllDistricts" />
            <select wire:model.live="ups" class="form-input" aria-label="UPS">
                <option value="">All UPS states</option>
                @foreach ($upsFilters as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            <select wire:model.live="monitors" class="form-input" aria-label="Monitors">
                <option value="">All devices</option>
                @foreach ($monitorFilters as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            @if ($screenSizes !== [] || $screen !== '')
                <select wire:model.live="screen" class="form-input" aria-label="Screen size">
                    <option value="">All screen sizes</option>
                    @foreach ($screenSizes as $size)
                        <option value="{{ $size }}">{{ $size }}-inch monitors</option>
                    @endforeach
                </select>
            @endif
            <select wire:model.live="perPage" class="form-input" aria-label="Rows per page">
                <option value="15">15 per page</option>
                <option value="30">30 per page</option>
                <option value="50">50 per page</option>
            </select>
            @if ($canExport)
                <a href="{{ route('assets.assets.export.excel', $exportParams) }}" class="btn btn-secondary btn-icon" title="Export Excel" aria-label="Export Excel">
                    <x-ui.file-icon type="excel" />
                </a>
                <a href="{{ route('assets.assets.export.pdf', $exportParams) }}" class="btn btn-secondary btn-icon" title="Export PDF" aria-label="Export PDF">
                    <x-ui.file-icon type="pdf" />
                </a>
            @endif
            <p class="pager-total" role="status">
                <b>{{ number_format($assets->total()) }}</b> {{ $assets->total() === 1 ? 'asset' : 'assets' }}
                {{ $filtersActive ? 'match your filters' : 'in total' }}
            </p>
        </div>

        <x-assets.filter-chips :chips="$analyticsChips" />

        <div class="ui-loading-host">
            <x-ui.table label="Assets" pin-first>
                <x-slot:head>
                    <tr>
                        <th>Asset</th>
                        @if (in_array('type_model', $visibleColumns))
                            <th>Type / Model</th>
                        @endif
                        @if (in_array('processor', $visibleColumns))
                            <th>Processor</th>
                        @endif
                        @if (in_array('screen_size', $visibleColumns))
                            <th>Screen Size</th>
                        @endif
                        @if (in_array('department', $visibleColumns))
                            <th>Department</th>
                        @endif
                        @if (in_array('location', $visibleColumns))
                            <th>Location</th>
                        @endif
                        @if (in_array('assigned_to', $visibleColumns))
                            <th>Assigned To</th>
                        @endif
                        @if (in_array('connected_to', $visibleColumns))
                            <th>Connected To</th>
                        @endif
                        @if (in_array('status', $visibleColumns))
                            <th>Status</th>
                        @endif
                        @if (in_array('ups', $visibleColumns))
                            <th>UPS</th>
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
                    <tr wire:key="asset-{{ $asset->id }}">
                        <td>
                            <span class="ui-cell-stack">
                                <a href="{{ route('assets.show', $asset) }}" class="ui-person-name">{{ $asset->asset_name }}</a>
                                <span class="ui-person-sub mono">{{ $asset->serial_number ?: 'No serial' }}</span>
                                @if (filled($asset->tag_no))
                                    <span class="ui-person-sub mono">Tag: {{ $asset->tag_no }}</span>
                                @endif
                            </span>
                        </td>
                        @if (in_array('type_model', $visibleColumns))
                            <td>
                            <span class="ui-cell-stack">
                                <span>{{ $assetTypes[$asset->asset_type] ?? $asset->asset_type }}</span>
                                <span class="ui-person-sub">{{ $asset->assetModel ? trim(($asset->assetModel->manufacturer?->name ?? '').' '.$asset->assetModel->name) : 'No model' }}</span>
                            </span>
                        </td>
                        @endif
                        @if (in_array('processor', $visibleColumns))
                            <td>
                            @if (App\Models\IctAsset::supportsProcessor($asset->device_category, $asset->asset_type))
                                <span class="mono">{{ $asset->cpu_name ?: '—' }}</span>
                            @endif
                        </td>
                        @endif
                        @if (in_array('screen_size', $visibleColumns))
                            <td class="nowrap">
                                @if (App\Models\IctAsset::isMonitorType($asset->asset_type))
                                    {{ $asset->screen_size_inches ? App\Models\IctAsset::formatScreenSize($asset->screen_size_inches).'"' : '—' }}
                                @endif
                            </td>
                        @endif
                        @if (in_array('department', $visibleColumns))
                            <td>{{ $asset->department?->department_name ?: '—' }}</td>
                        @endif
                        @if (in_array('location', $visibleColumns))
                            <td>
                            <span class="ui-cell-stack">
                                <span>{{ $asset->district?->district_name ?: 'No district' }}</span>
                                <span class="ui-person-sub">{{ $asset->actual_location ?: ($asset->region?->region_name ?: 'No region') }}</span>
                            </span>
                        </td>
                        @endif
                        @if (in_array('assigned_to', $visibleColumns))
                            <td @class(['nowrap', 'cell-muted' => ! $asset->assignedTo && ! $asset->is_general_use])><x-assets.assignee :asset="$asset" /></td>
                        @endif
                        @if (in_array('connected_to', $visibleColumns))
                            <td>
                                @if ($asset->host)
                                    <a href="{{ route('assets.show', $asset->host) }}">{{ $asset->host->asset_name }}</a>
                                @elseif (App\Models\IctAsset::isMonitorType($asset->asset_type))
                                    <span class="cell-muted">Not connected</span>
                                @endif
                            </td>
                        @endif
                        @if (in_array('status', $visibleColumns))
                            <td><x-ui.status-pill domain="asset" :status="$asset->status" /></td>
                        @endif
                        @if (in_array('ups', $visibleColumns))
                            <td>
                            @if (App\Models\IctAsset::supportsUps($asset->device_category, $asset->asset_type))
                                @if ($asset->has_ups)
                                    <x-ui.status-pill :tone="$asset->ups_status === 'Spoiled' ? 'danger' : 'success'" :label="'UPS: '.($asset->ups_status ?: 'Unknown')" />
                                @else
                                    <span class="cell-muted">No UPS</span>
                                @endif
                            @endif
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
                    <x-ui.empty-row :colspan="count($visibleColumns)" icon="laptop" title="No assets found for your filters." description="Try a different search or clear the filters." />
                @endforelse

                <x-slot:footer>
                    <p class="pager-summary">
                        Showing {{ $assets->firstItem() ?? 0 }} - {{ $assets->lastItem() ?? 0 }} of {{ $assets->total() }} assets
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
        <x-ui.modal :title="$editingAssetId ? 'Edit Asset' : 'Add Asset'" close="closeForm()" size="lg" icon="laptop">
            <div class="ui-form-grid">
                <x-ui.select label="Asset Type" wire:model.live="form.asset_type">
                    <option value="">Select type</option>
                    @foreach ($assetTypes as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.input label="Asset Name" wire:model.defer="form.asset_name" />

                <x-ui.input label="Serial Number" wire:model.defer="form.serial_number" class="mono" />
                <div>
                    <x-assets.model-select :models="$models" />
                    <x-assets.add-model-button :can="$canAddModel" :open="$showNewModel" />
                </div>
                <x-assets.add-model-panel :can="$canAddModel" :open="$showNewModel" :asset-type="$form['asset_type']" :types="$assetTypes" :manufacturers="$newModelManufacturers" />

                @if ($formIsMonitor)
                    @if ($canLinkMonitors)
                        <x-form.searchable-select
                            label="Connected to computer"
                            model="form.host_asset_id"
                            search="searchComputers"
                            :initial-label="$monitorHost?->asset_name ?? ''"
                            :reset-key="$editingAssetId"
                            placeholder="Not connected: search a desktop or all-in-one"
                            hint="Only an Active monitor can be connected, to a computer in its region that is Active or In Repair."
                            :live="true"
                        />
                    @endif
                    <x-ui.input label="Screen size (inches)" type="number" step="0.1" min="10" max="100" wire:model.defer="form.screen_size_inches" hint="Optional, for example 23.8" />
                @endif

                @if ($monitorHost)
                    <div class="span-2">
                        <p class="ui-hint">
                            These follow the computer {{ $monitorHost->asset_name }}. Change them there, or disconnect the monitor.
                            A status other than Active disconnects and unassigns it.
                        </p>
                    </div>
                    <x-ui.input label="Assigned To" id="f-follow-holder" :value="$monitorHost->assigneeLabel() ?: 'Nobody'" disabled :error="false" />
                    <x-ui.input label="General use" id="f-follow-general" :value="$monitorHost->is_general_use ? 'Yes' : 'No'" disabled :error="false" />
                @else
                    <div class="field-check">
                        <x-ui.checkbox label="General use (not assigned to a person)" description="Shared by several people, for example a printer or a shared PC" wire:model.live="form.is_general_use" id="f-form-is-general-use" />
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
                @endif
                <x-ui.input label="Previous Assigned" id="f-previous-assigned" :value="$previousAssignedLabel ?: 'None'" disabled :error="false" />
                <x-assets.assignment-change :show="$askAssignmentChange" />

                <x-ui.select label="Status" wire:model.defer="form.status">
                    @foreach ($statusOptions as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </x-ui.select>
                @if ($monitorHost)
                    <x-ui.input label="Location" id="f-follow-district" :value="$monitorHost->district?->district_name ?: 'No location'" disabled :error="false" />
                    <x-ui.input label="Actual Location" id="f-follow-actual-location" :value="$monitorHost->actual_location ?: 'Not recorded'" disabled :error="false" />
                    <x-ui.input label="Department" id="f-follow-department" :value="$monitorHost->department?->department_name ?: 'No department'" disabled :error="false" />
                @else
                    <x-ui.select label="Location" wire:model.defer="form.district_id" :hint="$locationHint">
                        <option value="">Select location</option>
                        @foreach ($formDistricts as $district)
                            <option value="{{ $district->id }}">{{ $district->district_name }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input label="Actual Location" wire:model.defer="form.actual_location" placeholder="e.g. Server Room, 2nd Floor" />

                    <x-ui.select label="Department" wire:model.defer="form.department_id">
                        <option value="">Select department</option>
                        @foreach ($departments as $department)
                            <option value="{{ $department->id }}">{{ $department->department_name }}</option>
                        @endforeach
                    </x-ui.select>
                @endif
                <x-ui.input label="Asset Tag" wire:model.defer="form.tag_no" class="mono" placeholder="GWCL/FOE/YEAR/NUMBER" maxlength="100" />

                <x-ui.input label="Date" type="date" wire:model.defer="form.purchased_at" />

                <x-assets.actor-region :region="$actorRegion" />

                @if ($formSupportsProcessor)
                    <div class="span-2">
                        <x-ui.input label="Processor" wire:model.defer="form.cpu_name" placeholder="e.g. Intel core i7-1255U CPU@2.40GHz, Ultra 7-115U" />
                    </div>
                @endif

                @if ($formSupportsUps)
                    <div class="span-2">
                        <x-ui.checkbox label="On a UPS" description="Tick if this device is connected to a UPS." wire:model.live="form.has_ups" id="f-has-ups" />
                    </div>
                    @if ($form['has_ups'])
                        <x-ui.select label="UPS condition" wire:model.defer="form.ups_status" required>
                            <option value="">Select condition</option>
                            @foreach ($upsStatuses as $option)
                                <option value="{{ $option }}">{{ $option }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.input label="UPS notes" wire:model.defer="form.ups_notes" placeholder="Optional" />
                    @endif
                @endif

                @if ($formSupportsRack)
                    <x-assets.rack-fields :racks="$rackOptions" :chosen="filled($form['rack_id'] ?? null)" />
                @endif

                <div class="span-2">
                    <x-ui.textarea label="Notes" wire:model.defer="form.notes" rows="3" />
                </div>
                <div class="span-2">
                    <x-ui.textarea label="Status reason" wire:model.defer="form.status_reason" rows="2" hint="Required when the status is Damaged (e.g. faulty power button)." />
                </div>

                <x-assets.history :transfers="$history" :editing="(bool) $editingAssetId" />
            </div>

            <x-slot:footer>
                <button type="button" wire:click="closeForm" class="btn btn-secondary">Cancel</button>
                <button type="button" wire:click="save" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">
                    {{ $editingAssetId ? 'Update Asset' : 'Create Asset' }}
                </button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    @if ($showForm && $confirmNoAssignee)
        <x-ui.modal title="Nobody is assigned to this asset" description="Assigned To is empty and General use is not ticked." close="dismissNoAssigneeWarning()" icon="triangle-alert" tone="warning">
            <p>
                {{ $editingAssetId ? 'Update' : 'Create' }} it anyway? It will show as Unassigned on the dashboard until someone is assigned or it is marked General use.
            </p>
            <x-slot:footer>
                <button type="button" wire:click="dismissNoAssigneeWarning" class="btn btn-secondary">Go back</button>
                <button type="button" wire:click="saveWithoutAssignee" class="btn btn-primary" wire:loading.attr="disabled" wire:target="saveWithoutAssignee">
                    {{ $editingAssetId ? 'Update anyway' : 'Create anyway' }}
                </button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    @if ($deletingAssetId)
        <x-assets.delete-modal :name="$deletingName" />
    @endif
</div>
