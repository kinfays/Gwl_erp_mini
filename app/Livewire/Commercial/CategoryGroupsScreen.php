<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\CategoryGroups;
use Livewire\Component;

/**
 * Commercial > Category groups (super_admin only; docs/23-module-commercial.md): which service categories are Private, MDAs or
 * Not counted. Code, name, group and "confirmed" per category; a new code can be added; nothing is deleted. Every rule (who, the
 * checks, the audit, the books version and the rebuild of the facts) is CategoryGroups::save()'s: this screen only collects
 * the form.
 */
class CategoryGroupsScreen extends Component
{
    use EnforcesModuleAccess;
    use ScopesCommercialByActor;

    /** @var array<string, array{name: string, segment: string, confirmed: bool}> code => row */
    public array $rows = [];

    public string $newCode = '';

    public string $newName = '';

    public string $newSegment = CategoryGroups::OTHERS;

    public ?string $saved = null;

    public function mount(): void
    {
        $this->enforceCommercial();
        abort_unless(CategoryGroups::mayEdit($this->actor()), 403, 'Only the system administrator changes the category groups.');
        $this->load();
    }

    public function save(): void
    {
        abort_unless(CategoryGroups::mayEdit($this->actor()), 403);
        $rows = $this->rows;

        if (trim($this->newCode) !== '') {
            $code = CategoryGroups::normalise($this->newCode);

            if (isset($rows[$code])) {
                $this->addError('newCode', 'Category '.$code.' is already in the list.');

                return;
            }

            $rows[$code] = ['name' => $this->newName, 'segment' => $this->newSegment, 'confirmed' => true];
        }

        $changed = $this->run(fn () => CategoryGroups::save($this->actor(), $rows), 'form');
        $this->newCode = $this->newName = '';
        $this->newSegment = CategoryGroups::OTHERS;
        $this->saved = $changed === []
            ? 'Nothing changed.'
            : 'Saved '.count($changed).' '.(count($changed) === 1 ? 'category' : 'categories').'. The monthly figures are being worked out again for the new groups; this can take a few minutes.';
        $this->load();
    }

    protected function load(): void
    {
        CategoryGroups::flush();
        $this->rows = collect(CategoryGroups::map())
            ->map(fn (array $row) => ['name' => $row['name'], 'segment' => $row['segment'], 'confirmed' => $row['confirmed']])
            ->all();
    }

    public function render()
    {
        return view('livewire.commercial.category-groups', [
            'groups' => CategoryGroups::GROUPS,
            'counts' => collect($this->rows)->countBy('segment')->all(),
        ]);
    }
}
