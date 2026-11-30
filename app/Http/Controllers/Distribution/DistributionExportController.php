<?php

namespace App\Http\Controllers\Distribution;

use App\Exports\Shared\TitledReportExport;
use App\Http\Controllers\Concerns\EnforcesModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\District;
use App\Models\Permission;
use App\Models\Region;
use App\Models\User;
use App\Services\Commercial\CommercialExportService;
use App\Services\Commercial\NrwService;
use App\Services\Distribution\DistributionScope;
use App\Services\Distribution\SivExportService;
use App\Services\Distribution\SivService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Excel downloads of Supply Input Volumes: the month view (one month, the districts of one region the user reaches) and the
 * year view (one district, one year). Need distribution.export AND distribution.view (route and here); districts are resolved
 * inside DistributionScope (outside reach = 404). The workbook is the shared TitledReportExport (text cells stay text). One
 * audit row of ids and counts per download.
 */
class DistributionExportController extends Controller
{
    use EnforcesModuleAccess;

    public function month(Request $request, DistributionScope $scope, SivService $siv, SivExportService $exports)
    {
        $user = $this->authorizeExport($request, $scope);

        $year = $this->yearParam($request) ?? abort(404);
        $monthNumber = (int) $request->query('month');
        abort_unless($monthNumber >= 1 && $monthNumber <= 12, 404);
        $month = Carbon::create($year, $monthNumber, 1)->startOfDay();

        // One region per file: the user's own, or (super_admin / Head Office reading every region) the one named, else the first.
        $regionId = $scope->readsManyRegions($user)
            ? ($request->query('region') ?: $scope->regions($user)->orderBy('region_name')->value('regions.id'))
            : null;
        $districts = $scope->districtsIn($user, $regionId)->with('region')->orderBy('district_name')->get();
        abort_if($districts->isEmpty(), 404);

        $table = $siv->monthTable($districts, $month);
        $regionLabel = $districts->pluck('region.region_name')->unique()->implode(', ');
        $report = $exports->month($table, $regionLabel);

        AuditLog::record('distribution.export_siv_month', Permission::MODULE_DISTRIBUTION, Region::class, (int) $districts->first()->region_id, null, null, [
            'period' => $month->format('Y-m'),
            'district_count' => $table['count'],
            'entered_count' => $table['entered'],
        ]);

        $filename = 'supply-input-volumes-'.(Str::slug($regionLabel) ?: 'region').'-'.$month->format('Y-m').'.xlsx';

        return Excel::download(new TitledReportExport($report, now()), $filename);
    }

    public function year(Request $request, string $district, DistributionScope $scope, SivExportService $exports)
    {
        $user = $this->authorizeExport($request, $scope);

        /** @var District $found */
        $found = $scope->findDistrict($user, $district);
        $year = $this->yearParam($request) ?? today()->year;

        $report = $exports->year($found, $year);

        AuditLog::record('distribution.export_siv_year', Permission::MODULE_DISTRIBUTION, District::class, $found->id, null, null, [
            'year' => $year,
            'row_count' => $report['row_count'],
        ]);

        $filename = 'supply-input-volumes-'.(Str::slug($found->district_name) ?: 'district-'.$found->id).'-'.$year.'.xlsx';

        return Excel::download(new TitledReportExport($report, now()), $filename);
    }

    /**
     * Non-revenue water, volumes only (NrwService, Distribution reach): distribution.export AND distribution.view_nrw, both
     * modules on. The payload carries no money and no estimated share (NrwService removes them), so neither can be printed.
     * Capped by gwl.nrw_export_max_rows; one audit row of counts.
     */
    public function nrw(Request $request, DistributionScope $scope, NrwService $nrw, CommercialExportService $exports)
    {
        abort_unless(NrwService::enabled(), 404);
        $this->enforceModule($request, Permission::MODULE_DISTRIBUTION);
        $user = $request->user();
        abort_unless($scope->can($user, 'distribution.export') && $scope->can($user, 'distribution.view_nrw'), 403, 'You do not have permission to export the NRW figures.');

        $report = $nrw->report($user, NrwService::REACH_DISTRIBUTION, $request->query('region'), (string) $request->query('month'));
        abort_unless($report['month'], 404);
        $result = $exports->nrw($report);
        $cap = (int) config('gwl.nrw_export_max_rows', 2000);

        if ($result['row_count'] > $cap) {
            return redirect()->back(fallback: route('distribution.nrw'))->with('error', 'This download has '.number_format($result['row_count']).' rows, over the limit of '.number_format($cap).'.');
        }

        AuditLog::record('distribution.export_nrw', Permission::MODULE_DISTRIBUTION, Region::class, (int) $report['region_id'], null, null, [
            'period' => $report['month'],
            'districts' => count($report['rows']),
            'ok_districts' => $report['total']['ok_count'] ?? 0,
            'rows' => $result['row_count'],
        ]);

        $filename = 'nrw-volumes-'.(Str::slug((string) $report['region_name']) ?: 'region').'-'.$report['month'].'.xlsx';

        return Excel::download(new TitledReportExport($result, now()), $filename);
    }

    protected function authorizeExport(Request $request, DistributionScope $scope): User
    {
        abort_unless(config('gwl.distribution_module_enabled'), 404);
        $this->enforceModule($request, Permission::MODULE_DISTRIBUTION);

        $user = $request->user();
        abort_unless($scope->can($user, 'distribution.export') && $scope->can($user, 'distribution.view'), 403, 'You do not have permission to export supply input volumes.');

        return $user;
    }

    protected function yearParam(Request $request): ?int
    {
        $year = $request->query('year');

        return is_numeric($year) && (int) $year >= 2000 && (int) $year <= 2100 ? (int) $year : null;
    }
}
