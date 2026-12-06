<?php

namespace App\Http\Controllers\Commercial;

use App\Http\Controllers\Concerns\EnforcesModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Services\Agent\AgentModuleRegistry;
use App\Services\Commercial\CategoryGroups;
use App\Services\Commercial\CommercialScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Thin: the route middleware (module + permission), the Livewire components and CommercialScope do the real checks. What a
 * user reaches is never decided here (docs/23-module-commercial.md).
 */
class CommercialController extends Controller
{
    use EnforcesModuleAccess;

    public function home(Request $request): View
    {
        $this->enforceCommercial($request);

        return view('commercial.page', ['screen' => 'commercial.overview', 'title' => 'Commercial: overview']);
    }

    /** The districts table; a district-confined user lands on their own district's page instead. */
    public function districts(Request $request, CommercialScope $scope): View|RedirectResponse
    {
        $this->enforceCommercial($request);

        if ($districtId = $scope->ownDistrictId($request->user())) {
            return redirect()->route('commercial.district', ['district' => $districtId] + $request->only('month', 'segment'));
        }

        return view('commercial.page', ['screen' => 'commercial.districts', 'title' => 'Commercial: districts']);
    }

    public function district(Request $request, string $district, CommercialScope $scope): View
    {
        $this->enforceCommercial($request);

        // 404 outside the user's reach, before the page is drawn.
        $found = $scope->findDistrict($request->user(), $district);

        return view('commercial.page', ['screen' => 'commercial.district-page', 'title' => 'Commercial: '.$found->district_name, 'params' => ['districtId' => $found->id]]);
    }

    public function rankings(Request $request): View
    {
        $this->enforceCommercial($request);

        return view('commercial.page', ['screen' => 'commercial.rankings', 'title' => 'Commercial: where you stand']);
    }

    public function debtors(Request $request): View
    {
        $this->enforceCommercial($request);

        return view('commercial.page', ['screen' => 'commercial.debtors', 'title' => 'Commercial: debtors and age of arrears']);
    }

    public function growth(Request $request): View
    {
        $this->enforceCommercial($request);

        return view('commercial.page', ['screen' => 'commercial.customer-growth', 'title' => 'Commercial: customer growth']);
    }

    public function trends(Request $request): View
    {
        $this->enforceCommercial($request);

        return view('commercial.page', ['screen' => 'commercial.trends', 'title' => 'Commercial: trends and insights']);
    }

    public function uploads(Request $request, CommercialScope $scope): View
    {
        $this->enforceCommercial($request);
        abort_unless($scope->mayUpload($request->user()), 403, 'The monthly billing report is uploaded by the regional office.');

        return view('commercial.page', ['screen' => 'commercial.uploads', 'title' => 'Commercial: uploads']);
    }

    public function targets(Request $request, CommercialScope $scope): View
    {
        $this->enforceCommercial($request);
        // Everyone with commercial.view reads the targets of their reach; only the RCOM and super_admin edit (screen + service).
        abort_unless($scope->canRead($request->user()), 403, 'You do not have access to Commercial figures.');

        return view('commercial.page', ['screen' => 'commercial.targets', 'title' => 'Commercial: monthly targets']);
    }

    /** Non-revenue water (NrwService): commercial.view_nrw (route, here, and the component) and some reach. */
    public function nrw(Request $request, CommercialScope $scope): View
    {
        $this->enforceCommercial($request);
        abort_unless(config('gwl.distribution_module_enabled'), 404);
        abort_unless($scope->can($request->user(), 'commercial.view_nrw'), 403, 'You do not have access to the NRW figures.');

        return view('commercial.page', ['screen' => 'commercial.nrw', 'title' => 'Commercial: non-revenue water (NRW)']);
    }

    /** The category groups (Private / MDAs / Not counted): super_admin only, re-checked by the screen and CategoryGroups::save(). */
    public function categories(Request $request): View
    {
        $this->enforceCommercial($request);
        abort_unless(CategoryGroups::mayEdit($request->user()), 403, 'Only the system administrator changes the category groups.');

        return view('commercial.page', ['screen' => 'commercial.category-groups-screen', 'title' => 'Commercial: category groups']);
    }

    /**
     * The read-only Commercial assistant (docs/24-agent-platform.md). The route exists only while gwl.agent_enabled and
     * gwl.commercial_agent_enabled are on; whether it is switched on is AgentAccess's (the screen says when it is off).
     */
    public function assistant(Request $request, AgentModuleRegistry $modules): View
    {
        $this->enforceCommercial($request);
        abort_unless((bool) $modules->find('commercial')?->userMayUse($request->user()), 403);

        return view('commercial.page', ['screen' => 'agent.assistant', 'title' => 'Commercial: assistant', 'params' => ['module' => 'commercial']]);
    }

    protected function enforceCommercial(Request $request): void
    {
        abort_unless(config('gwl.commercial_module_enabled'), 404);
        $this->enforceModule($request, Permission::MODULE_COMMERCIAL);
    }
}
