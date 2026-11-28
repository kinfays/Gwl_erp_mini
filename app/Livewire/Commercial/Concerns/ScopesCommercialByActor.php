<?php

namespace App\Livewire\Commercial\Concerns;

use App\Models\Permission;
use App\Models\Region;
use App\Models\User;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\Vocabulary;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The Livewire-side wrapper of CommercialScope. A separate trait from the Assets, Health & Safety, Blog, G-Water, Finance and
 * Distribution ones on purpose (CLAUDE.md: scoping traits are not shared), and it holds no rule of its own: the rules live in
 * CommercialScope, which the services call too. Every Commercial component uses it.
 *
 * Someone who reads more than one region (super_admin; Head Office with the read-all switch) picks the region on screen
 * ($regionId); for everyone else the pick is ignored by the scope.
 */
trait ScopesCommercialByActor
{
    /** super_admin (and Head Office reading every region): the region on screen. Ignored for everyone else. */
    public $regionId = null;

    protected function enforceCommercial(): void
    {
        abort_unless(config('gwl.commercial_module_enabled'), 404);
        $this->enforceLivewireModule(Permission::MODULE_COMMERCIAL);
    }

    protected function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    protected function scope(): CommercialScope
    {
        return app(CommercialScope::class);
    }

    protected function guard(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            abort_unless(Auth::user() && $this->scope()->can($this->actor(), $permission), 403, 'You do not have permission to do that.');
        }
    }

    protected function allows(string $permission): bool
    {
        return $this->scope()->can($this->actor(), $permission);
    }

    protected function picksRegion(): bool
    {
        return $this->scope()->readsManyRegions($this->actor());
    }

    /** The region on screen (the user's own, or the one picked inside the reach), null with no reach. */
    protected function currentRegionId(): ?int
    {
        return $this->scope()->regionFor($this->actor(), $this->regionId);
    }

    /** @return Collection<int, Region> */
    protected function regionChoices(): Collection
    {
        return $this->picksRegion() ? $this->scope()->regions($this->actor())->orderBy('region_name')->get() : collect();
    }

    protected function normaliseSegment(?string $segment): string
    {
        return Vocabulary::segment($segment);
    }

    /**
     * Runs a service call, turning its validation errors (keyed by field) into errors under `$prefix`.
     */
    protected function run(callable $action, string $prefix = 'form'): mixed
    {
        try {
            return $action();
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn (array $messages, string $key) => ["{$prefix}.{$key}" => $messages])->all()
            );
        }
    }

    /** @return array<string, mixed> what every Commercial view needs for the region picker, the switch and the notices. */
    protected function commonView(): array
    {
        $scope = $this->scope();
        $actor = $this->actor();

        return [
            'picksRegion' => $this->picksRegion(),
            'regionChoices' => $this->regionChoices(),
            'hasReach' => $scope->hasReach($actor),
            'scopeLevel' => $scope->level($actor),
            'segments' => Vocabulary::SEGMENTS,
            'canExport' => $scope->mayExport($actor),
            'seesCustomers' => $scope->seesCustomers($actor),
        ];
    }
}
