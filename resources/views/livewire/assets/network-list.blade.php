<div>
    @php
        $viewer = auth()->user();
        $canCreate = $viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.create');
        $canEdit = $viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.edit');
        $canImport = $canCreate && ($viewer->hasRoles('super_admin') || $viewer->hasPermission('assets.import'));
    @endphp

    <x-ui.page-header title="Network" description="Routers, switches, access points, MiFi and P2P radios.">
        @if ($canCreate)
            <x-slot:actions>
                @if ($canImport)
                    <a href="{{ route('assets.import.network') }}" class="btn btn-secondary">
                        <x-ui.icon name="upload" />
                        Upload network devices
                    </a>
                @endif
                <button type="button" wire:click="openCreate" class="btn btn-primary">
                    <x-ui.icon name="plus" />
                    Add Network Device
                </button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    <x-ui.card :padded="false">
        <div class="ui-toolbar" role="search" aria-label="Filter network devices">
            <div class="ui-input-wrap toolbar-grow">
                <x-ui.icon name="search" class="ui-input-icon" />
                <input type="text" wire:model.live="search" class="form-input ui-input has-icon" placeholder="Search name, serial, model, IP, SSID, location, number" aria-label="Search network devices">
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
                <a href="{{ route('assets.network.export.excel', $exportParams) }}" class="btn btn-secondary btn-icon" title="Export Excel" aria-label="Export Excel">
                    <x-ui.file-icon type="excel" />
                </a>
                <a href="{{ route('assets.network.export.pdf', $exportParams) }}" class="btn btn-secondary btn-icon" title="Export PDF" aria-label="Export PDF">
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
            <x-ui.table label="Network devices" pin-first>
                <x-slot:head>
                    <tr>
                        <th>Device</th>
                        @if (in_array('type_model', $visibleColumns))
                            <th>Type / Model</th>
                        @endif
                        @if (in_array('network', $visibleColumns))
                            <th>Network</th>
                        @endif
                        @if (in_array('phone_number', $visibleColumns))
                            <th>Phone Number</th>
                        @endif
                        @if (in_array('credentials', $visibleColumns))
                            <th>Credentials</th>
                        @endif
                        @if (in_array('location', $visibleColumns))
                            <th>Location</th>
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
                    @php($revealed = $canViewSecrets && $revealedAssetId === $asset->id)
                    <tr wire:key="network-{{ $asset->id }}">
                        <td>
                            <span class="ui-cell-stack">
                                <a href="{{ route('assets.show', $asset) }}" class="ui-person-name">{{ $asset->asset_name }}</a>
                                <span class="ui-person-sub mono">{{ $asset->serial_number ?: 'No serial' }}</span>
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
                        @if (in_array('network', $visibleColumns))
                            <td>
                            <span class="ui-cell-stack">
                                <span class="mono">{{ $asset->device_ip ?: 'No IP' }}</span>
                                <span class="ui-person-sub">SSID: {{ $asset->ssid ?: 'n/a' }}</span>
                            </span>
                        </td>
                        @endif
                        @if (in_array('phone_number', $visibleColumns))
                            @php($number = \App\Models\IctAsset::networkHasPhoneNumber($asset->device_category, $asset->asset_type) ? $asset->device_phone_number : null)
                            <td @class(['nowrap', 'mono', 'cell-muted' => ! $number])>{{ $number ?: '—' }}</td>
                        @endif
                        @if (in_array('credentials', $visibleColumns))
                            <td>
                            @if ($canViewSecrets)
                                <div class="secret-cell">
                                    <span class="ui-cell-stack mono">
                                        <span>Login: {{ $revealed ? ($asset->login_password ?: 'n/a') : '••••••••' }}</span>
                                        <span>SSID: {{ $revealed ? ($asset->ssid_password ?: 'n/a') : '••••••••' }}</span>
                                    </span>
                                    <button type="button" wire:click="toggleReveal({{ $asset->id }})" class="btn btn-ghost btn-sm btn-icon" aria-pressed="{{ $revealed ? 'true' : 'false' }}" title="{{ $revealed ? 'Hide' : 'Reveal' }}" aria-label="{{ $revealed ? 'Hide' : 'Reveal' }} credentials for {{ $asset->asset_name }}">
                                        <x-ui.icon :name="$revealed ? 'eye-off' : 'eye'" />
                                    </button>
                                </div>
                            @else
                                <span class="ui-hint">Restricted</span>
                            @endif
                        </td>
                        @endif
                        @if (in_array('location', $visibleColumns))
                            <td>
                            <span class="ui-cell-stack">
                                <span>{{ $asset->district?->district_name ?: 'No district' }}</span>
                                <span class="ui-person-sub">{{ $asset->actual_location ?: 'No location note' }}</span>
                            </span>
                        </td>
                        @endif
                        @if (in_array('status', $visibleColumns))
                            <td><x-ui.status-pill domain="asset" :status="$asset->status" /></td>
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
                    <x-ui.empty-row :colspan="count($visibleColumns)" icon="network" title="No network devices found for your filters." description="Try a different search or clear the filters." />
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
        <x-ui.modal :title="$editingAssetId ? 'Edit Network Device' : 'Add Network Device'" close="closeForm()" size="lg" icon="network">
            <div class="ui-form-grid">
                <x-ui.select label="Device Type" wire:model.live="form.asset_type">
                    <option value="">Select type</option>
                    @foreach ($assetTypes as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>
                <div>
                    <x-assets.model-select :models="$models" />
                    <x-assets.add-model-button :can="$canAddModel" :open="$showNewModel" />
                </div>
                <x-assets.add-model-panel :can="$canAddModel" :open="$showNewModel" :asset-type="$form['asset_type']" :types="$assetTypes" :manufacturers="$newModelManufacturers" />

                <x-ui.input label="Asset Name" wire:model.defer="form.asset_name" />
                <x-ui.input label="UserName" wire:model.defer="form.device_username" autocomplete="off" />

                <x-ui.input label="Login Password" type="password" wire:model.defer="form.login_password" :placeholder="$editingAssetId ? 'Leave blank to keep current' : ''" autocomplete="new-password" />
                <x-ui.input label="SSID" wire:model.defer="form.ssid" />

                <x-ui.input label="SSID Password" type="password" wire:model.defer="form.ssid_password" :placeholder="$editingAssetId ? 'Leave blank to keep current' : ''" autocomplete="new-password" />
                <x-ui.input label="Management IP" wire:model.defer="form.device_ip" class="mono" inputmode="decimal" />

                <x-ui.select label="District" wire:model.defer="form.district_id">
                    <option value="">Select district</option>
                    @foreach ($formDistricts as $district)
                        <option value="{{ $district->id }}">{{ $district->district_name }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.input label="Serial Number" wire:model.defer="form.serial_number" class="mono" />

                <x-ui.select label="Status" wire:model.defer="form.status">
                    @foreach ($statusOptions as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.input label="Actual Location" wire:model.defer="form.actual_location" placeholder="e.g. Server Room, 2nd Floor" />
                @if (\App\Models\IctAsset::networkHasPhoneNumber('network', $form['asset_type'] ?? null))
                    <x-ui.input label="Phone Number" type="tel" wire:model.defer="form.device_phone_number" hint="The number of the SIM in the MiFi." />
                @endif

                <x-assets.actor-region :region="$actorRegion" label="NetRegion" />

                @if ($formSupportsRack)
                    <x-assets.rack-fields :racks="$rackOptions" :chosen="filled($form['rack_id'] ?? null)" />
                @endif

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

    @if ($deletingAssetId)
        <x-assets.delete-modal :name="$deletingName" />
    @endif
</div>
