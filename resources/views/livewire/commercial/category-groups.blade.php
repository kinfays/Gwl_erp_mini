<div>
    <x-ui.page-header title="Category groups" description="Which service categories are Private or MDAs (Government), as in the company's Revenue Summary Report By Category, and which are Not counted. A Not counted category, and any category that is not in this list, is kept in the uploaded data but left out of every figure, list, chart and export. Moving a category into Private or MDAs takes effect when the figures are rebuilt (done for you after Save). Nothing is deleted: move a category to another group instead." />

    @if ($saved)
        <x-ui.alert tone="success" role="status" class="dash-row">{{ $saved }}</x-ui.alert>
    @endif

    @error('form.rows') <x-ui.alert tone="danger" role="alert" class="dash-row">{{ $message }}</x-ui.alert> @enderror

    <form wire:submit="save">
        <x-ui.card :title="'Categories ('.count($rows).'): '.collect($groups)->map(fn ($label, $key) => $label.' '.($counts[$key] ?? 0))->join(', ')" :padded="false" class="dash-row">
            <x-ui.table label="Service categories and their group" :sticky="false">
                <x-slot:head>
                    <tr>
                        <th scope="col">Code</th>
                        <th scope="col">Name</th>
                        <th scope="col">Group</th>
                        <th scope="col">Confirmed</th>
                    </tr>
                </x-slot:head>
                @foreach ($rows as $code => $row)
                    <tr wire:key="cat-{{ $code }}">
                        <th scope="row">{{ $code }}</th>
                        <td>
                            <x-ui.input wire:model="rows.{{ $code }}.name" maxlength="120" :aria-label="'Name of category '.$code" />
                            @error('form.rows.'.$code.'.name') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </td>
                        <td>
                            <x-ui.select wire:model="rows.{{ $code }}.segment" :aria-label="'Group of category '.$code">
                                @foreach ($groups as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-ui.select>
                        </td>
                        <td>
                            <x-ui.checkbox label="Confirmed" :id="'confirmed-'.$code" wire:model="rows.{{ $code }}.confirmed" />
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="p-4"><p class="cell-muted">"Confirmed" means the Commercial team placed the category; an unconfirmed one stays Not counted until someone places it.</p></div>
        </x-ui.card>

        <x-ui.card title="Add a category" class="dash-row">
            <div class="com-toolbar">
                <x-ui.input label="Code" wire:model="newCode" maxlength="10" inputmode="numeric" />
                <x-ui.input label="Name" wire:model="newName" maxlength="120" />
                <x-ui.select label="Group" wire:model="newSegment">
                    @foreach ($groups as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>
            </div>
            @error('newCode') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
        </x-ui.card>

        <x-ui.button type="submit" variant="primary" icon="save">Save the groups</x-ui.button>
        <p class="cell-muted mt-2">Moving a category works out every live month's figures again (in the background, a queue worker is needed). Every change is recorded in the audit log.</p>
    </form>
</div>
