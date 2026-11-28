<?php

namespace App\Http\Controllers\Distribution;

use App\Http\Controllers\Concerns\EnforcesModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Services\Distribution\DistributionScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Thin: the route middleware (module + permission), the Livewire components and DistributionScope do the real checks. Which
 * districts a user reaches is never decided here (docs/22-module-distribution.md).
 */
class DistributionController extends Controller
{
    use EnforcesModuleAccess;

    /** The month view; a district manager (confined to one district) lands on their district's year view instead. */
    public function home(Request $request, DistributionScope $scope): View|RedirectResponse
    {
        $this->enforceDistribution($request);

        if ($districtId = $scope->ownDistrictId($request->user())) {
            if ($scope->districts($request->user())->whereKey($districtId)->exists()) {
                return redirect()->route('distribution.district', ['district' => $districtId]);
            }
        }

        return view('distribution.month');
    }

    public function district(Request $request, string $district, DistributionScope $scope): View
    {
        $this->enforceDistribution($request);

        // 404 outside the user's reach, before the page is drawn.
        $found = $scope->findDistrict($request->user(), $district);

        return view('distribution.district', ['districtId' => $found->id]);
    }

    protected function enforceDistribution(Request $request): void
    {
        abort_unless(config('gwl.distribution_module_enabled'), 404);
        $this->enforceModule($request, Permission::MODULE_DISTRIBUTION);
    }
}
