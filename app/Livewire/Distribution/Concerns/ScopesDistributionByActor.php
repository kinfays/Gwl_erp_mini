<?php

namespace App\Livewire\Distribution\Concerns;

use App\Models\District;
use App\Models\Permission;
use App\Models\Region;
use App\Models\User;
use App\Services\Distribution\DistributionScope;
use App\Services\Distribution\SivConflictException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The Livewire-side wrapper of DistributionScope. A separate trait from the Assets, Health & Safety, Blog, G-Water and Finance
 * ones on purpose (CLAUDE.md: scoping traits are not shared), and it holds no rule of its own: the rules live in
 * DistributionScope, which the services call too. Every Distribution component uses it.
 *
 * Someone who reads more than one region (super_admin; Head Office with the read-all switch) picks the region on screen
 * ($regionId); for everyone else the pick is ignored by the scope.
 */
trait ScopesDistributionByActor
{
    /** super_admin (and Head Office reading every region): the region on screen. Ignored for everyone else. */
    public $regionId = null;

    protected function enforceDistribution(): void
    {
        abort_unless(config('gwl.distribution_module_enabled'), 404);
        $this->enforceLivewireModule(Permission::MODULE_DISTRIBUTION);
    }

    protected function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    protected function scope(): DistributionScope
    {
        return app(DistributionScope::class);
    }

    protected function guard(string $permission): void
    {
        abort_unless(Auth::user() && $this->scope()->can($this->actor(), $permission), 403, 'You do not have permission to do that.');
    }

    protected function allows(string $permission): bool
    {
        return $this->scope()->can($this->actor(), $permission);
    }

    protected function picksRegion(): bool
    {
        return $this->scope()->readsManyRegions($this->actor());
    }

    /** @return Builder<District> the districts on screen: the user's reach, narrowed by the region pick. */
    protected function visibleDistricts(): Builder
    {
        return $this->scope()->districtsIn($this->actor(), $this->regionId);
    }

    /** The first region the user can pick, so a many-regions user never lands on every district at once. */
    protected function defaultRegionId(): ?int
    {
        return $this->picksRegion() ? $this->scope()->regions($this->actor())->orderBy('region_name')->value('regions.id') : null;
    }

    /** @return Collection<int, Region> */
    protected function regionChoices(): Collection
    {
        return $this->picksRegion() ? $this->scope()->regions($this->actor())->orderBy('region_name')->get() : collect();
    }

    /**
     * Runs a service call, turning its validation errors (keyed by field) into errors under `$prefix`, and an edit conflict
     * into an error on `{prefix}.conflict`.
     */
    protected function run(callable $action, string $prefix = 'form'): mixed
    {
        try {
            return $action();
        } catch (SivConflictException $conflict) {
            throw ValidationException::withMessages(["{$prefix}.conflict" => $conflict->getMessage()]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn (array $messages, string $key) => ["{$prefix}.{$key}" => $messages])->all()
            );
        }
    }

    /** @return array<string, mixed> what every Distribution view needs to draw the region picker and the read-only notice. */
    protected function regionView(): array
    {
        $scope = $this->scope();
        $actor = $this->actor();

        return [
            'picksRegion' => $this->picksRegion(),
            'regionChoices' => $this->regionChoices(),
            'canRecord' => $scope->mayRecord($actor),
            'hasReach' => $scope->hasReach($actor),
            'scopeLevel' => $scope->level($actor),
        ];
    }
}
