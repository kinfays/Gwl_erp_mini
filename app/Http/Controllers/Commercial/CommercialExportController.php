<?php

namespace App\Http\Controllers\Commercial;

use App\Exports\Shared\TitledReportExport;
use App\Http\Controllers\Concerns\EnforcesModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Services\Commercial\BreakdownService;
use App\Services\Commercial\CommercialExportService;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\DashboardService;
use App\Services\Commercial\NrwService;
use App\Services\Commercial\Vocabulary;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Commercial downloads (docs/23-module-commercial.md): Excel (shared TitledReportExport, text stays text) and PDF (shared
 * `exports.report-pdf`) of the overview, a district page and the rankings, and Excel of the customer lists (debtors, new
 * customers). Need commercial.export (route and here) AND commercial.view; the customer lists also commercial.view_customers.
 * Everything is read inside CommercialScope (out of reach = 404). Row caps in config. One audit row of ids and counts per
 * download, never a name, an account number or an amount.
 */
class CommercialExportController extends Controller
{
    use EnforcesModuleAccess;

    public const CUSTOMER_REPORTS = ['debtors', 'new_customers', 'growth_accounts'];

    public function download(Request $request, string $report, string $format, CommercialScope $scope, CommercialKpiService $kpi, CommercialExportService $exports): Response|RedirectResponse
    {
        abort_unless(config('gwl.commercial_module_enabled'), 404);
        $this->enforceModule($request, Permission::MODULE_COMMERCIAL);
        $user = $request->user();
        abort_unless($scope->mayExport($user), 403, 'You do not have permission to export Commercial figures.');

        $isCustomerList = in_array($report, self::CUSTOMER_REPORTS, true);
        abort_unless(in_array($format, ['xlsx', 'pdf'], true) && ! ($isCustomerList && $format === 'pdf'), 404);
        abort_if($isCustomerList && ! $scope->seesCustomers($user), 403, 'You do not have permission to export customer lists.');

        if ($report === 'dashboard') {
            return $this->dashboard($request, $format, $scope, $kpi, $exports);
        }

        if ($report === 'balances') {
            return $this->balances($request, $format, $scope, $kpi, $exports);
        }

        $segment = Vocabulary::segment($request->query('segment'));
        $region = $request->query('region');
        $district = $request->query('district') ? $scope->findDistrict($user, (string) $request->query('district')) : null;
        $context = $kpi->context($user, $district?->region_id ?? $region);
        $month = $kpi->monthFor($context, (string) $request->query('month'));
        abort_unless($month, 404);

        $result = match ($report) {
            'overview' => $exports->overview($user, $month, $segment, $region),
            'district' => $district ? $exports->district($user, $district, $month, $segment) : abort(404),
            'rankings' => $exports->rankings($user, $month, $region, $request->query('group')),
            // The category breakdown of the region, or of one district inside the reach (404 outside).
            'breakdown' => $exports->breakdown($user, $month, $district?->region_id ?? $region, $district),
            'debtors' => $exports->debtors($user, $month, $segment, $district, (string) $request->query('list', 'all'), (string) $request->query('search', '')),
            'new_customers' => $exports->newCustomers($user, $month, $segment, $district, (string) $request->query('window', 'month'), (string) $request->query('search', '')),
            'growth_accounts' => $exports->growthAccounts($user, $month, $segment, $district, (string) $request->query('list', 'disconnected'), (string) $request->query('search', '')),
            default => abort(404),
        };

        $isPdf = $format === 'pdf';
        $cap = $isPdf ? (int) config('gwl.commercial_export_pdf_max_rows', 1500) : (int) config('gwl.commercial_export_max_rows', 20000);

        if ($result['row_count'] > $cap) {
            return redirect()->back(fallback: route('commercial.home'))->with('error', 'This download has '.number_format($result['row_count']).' rows, over the limit of '.number_format($cap).'. Narrow it down (a district or a search) and try again.');
        }

        AuditLog::record('commercial.export_'.$report.'_'.$format, Permission::MODULE_COMMERCIAL, null, null, null, null, [
            'period' => $month,
            'segment' => $segment,
            'region_id' => $context['region_id'],
            'district_id' => $district?->id,
            'rows' => $result['row_count'],
        ]);

        $generatedAt = now();
        $filename = 'commercial_'.$report.'_'.(Str::slug($result['file']['region']) ?: 'region').'_'.$result['file']['period'].'_'.$segment.'.'.($isPdf ? 'pdf' : 'xlsx');

        if (! $isPdf) {
            return Excel::download(new TitledReportExport($result, $generatedAt), $filename);
        }

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('exports.report-pdf', ['report' => $result, 'generatedAt' => $generatedAt])->render());
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * The Overview's Dashboard tab as an A4 landscape PDF (no Excel in this change). Built from the SAME DashboardService
     * payload as the screen, for the same viewer and the same choices (from, to, segment, district, region); nothing is
     * recalculated. The district is resolved inside the reach first (404 outside, exactly as the screen). One audit row of
     * ids, the period, the group and counts: never a figure, a name or an amount.
     */
    protected function dashboard(Request $request, string $format, CommercialScope $scope, CommercialKpiService $kpi, CommercialExportService $exports): Response
    {
        abort_unless($format === 'pdf', 404);
        $user = $request->user();
        $dashboard = app(DashboardService::class);
        $segment = Vocabulary::segment($request->query('segment'));
        $region = $request->query('region');
        $context = $kpi->context($user, $region);
        $asked = $request->query('district');
        $district = null;

        if ($asked !== null && $asked !== '') {
            $district = $context['region_id']
                ? $scope->districtsIn($user, $context['region_id'])->where('districts.region_id', $context['region_id'])->whereKey((int) $asked)->first()
                : null;
            abort_unless($district && (string) $district->id === (string) $asked, 404);
        }

        $period = $dashboard->period($context['months'], $request->query('from'), $request->query('to'));
        $payload = $dashboard->build($user, $period, $segment, $region, $district);
        abort_unless($payload, 404);

        $generatedAt = now();
        $layout = $exports->dashboard($payload, $generatedAt);

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('exports.commercial-dashboard-pdf', ['report' => $layout])->render());
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();
        $output = $pdf->output();

        // Written once the PDF exists: ids, the period, the group and counts only.
        AuditLog::record('commercial.export_dashboard_pdf', Permission::MODULE_COMMERCIAL, null, null, null, null, [
            'from' => $payload['from'],
            'to' => $payload['to'],
            'months' => count($payload['months']),
            'segment' => $payload['segment'],
            'region_id' => $payload['region_id'],
            'district_id' => $payload['district_id'],
            'rows' => $layout['counts']['summary_rows'],
            'heat_rows' => $layout['counts']['heat_rows'],
            'ranking_rows' => $layout['counts']['ranking_rows'],
            'arrears_ages' => isset($payload['arrears_ages']),
        ]);

        $filename = 'commercial_dashboard_'.(Str::slug($layout['file']['region']) ?: 'region').'_'.$layout['file']['period'].'_'.$segment.'.pdf';

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * The Overview's Breakdown tab (BreakdownService) as Excel (Notes + four sheets) or an A4 landscape PDF, from the SAME
     * payload as the screen. Needs commercial.export AND commercial.view_customers (the tab reads customer rows). The district
     * is resolved inside the reach first (404 outside, exactly as the screen). One audit row of ids, the month, the group and
     * row counts per table: never a name, an account number, a route or an amount.
     */
    protected function balances(Request $request, string $format, CommercialScope $scope, CommercialKpiService $kpi, CommercialExportService $exports): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($scope->seesCustomers($user), 403, 'You do not have permission to export customer figures.');
        $segment = Vocabulary::segment($request->query('segment'));
        $region = $request->query('region');
        $context = $kpi->context($user, $region);
        $asked = $request->query('district');
        $district = null;

        if ($asked !== null && $asked !== '') {
            $district = $context['region_id']
                ? $scope->districtsIn($user, $context['region_id'])->where('districts.region_id', $context['region_id'])->whereKey((int) $asked)->first()
                : null;
            abort_unless($district && (string) $district->id === (string) $asked, 404);
        }

        $month = $kpi->monthFor($context, (string) $request->query('month'));
        abort_unless($month, 404);

        $payload = app(BreakdownService::class)->build($user, $month, $segment, $region, $district);
        abort_unless($payload, 404);

        $isPdf = $format === 'pdf';
        $generatedAt = now();
        $layout = $isPdf ? $exports->balancesPdf($payload, $generatedAt) : $exports->balances($payload);
        $counts = [
            'statuses' => $payload['has_customers'] ? count($payload['statuses']['rows']) : 0,
            'bills' => $payload['has_customers'] ? count($payload['bills']['rows']) : 0,
            'bands' => $payload['has_customers'] ? count($payload['bands']['rows']) : 0,
            'routes' => count($payload['routes']['rows']),
        ];
        $filename = 'commercial_balances_'.(Str::slug($layout['file']['region']) ?: 'region').'_'.$layout['file']['period'].'_'.$segment.'.'.($isPdf ? 'pdf' : 'xlsx');

        if (! $isPdf) {
            AuditLog::record('commercial.export_balances_xlsx', Permission::MODULE_COMMERCIAL, null, null, null, null, [
                'period' => $month, 'segment' => $segment, 'region_id' => $payload['region_id'], 'district_id' => $payload['district_id'], 'rows' => $counts,
            ]);

            return Excel::download(new TitledReportExport($layout, $generatedAt), $filename);
        }

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('exports.commercial-balances-pdf', ['report' => $layout])->render());
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();
        $output = $pdf->output();

        // Written once the PDF exists: ids, the month, the group and counts only.
        AuditLog::record('commercial.export_balances_pdf', Permission::MODULE_COMMERCIAL, null, null, null, null, [
            'period' => $month, 'segment' => $segment, 'region_id' => $payload['region_id'], 'district_id' => $payload['district_id'], 'rows' => $counts,
        ]);

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Non-revenue water (NrwService), Excel or PDF: commercial.export AND commercial.view_nrw (route and here), both modules on.
     * Money columns only with commercial.view (NrwService decides). Capped by gwl.nrw_export_max_rows; one audit row of counts.
     */
    public function nrw(Request $request, string $format, CommercialScope $scope, NrwService $nrw, CommercialExportService $exports): Response|RedirectResponse
    {
        abort_unless(NrwService::enabled(), 404);
        $this->enforceModule($request, Permission::MODULE_COMMERCIAL);
        $user = $request->user();
        abort_unless($scope->can($user, 'commercial.export') && $scope->can($user, 'commercial.view_nrw'), 403, 'You do not have permission to export the NRW figures.');
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 404);

        $report = $nrw->report($user, NrwService::REACH_COMMERCIAL, $request->query('region'), (string) $request->query('month'));
        abort_unless($report['month'], 404);
        $result = $exports->nrw($report);
        $cap = (int) config('gwl.nrw_export_max_rows', 2000);

        if ($result['row_count'] > $cap) {
            return redirect()->back(fallback: route('commercial.nrw'))->with('error', 'This download has '.number_format($result['row_count']).' rows, over the limit of '.number_format($cap).'.');
        }

        AuditLog::record('commercial.export_nrw_'.$format, Permission::MODULE_COMMERCIAL, null, null, null, null, [
            'period' => $report['month'],
            'region_id' => $report['region_id'],
            'districts' => count($report['rows']),
            'ok_districts' => $report['total']['ok_count'] ?? 0,
            'rows' => $result['row_count'],
            'money' => $report['money'],
        ]);

        $generatedAt = now();
        $filename = 'commercial_nrw_'.(Str::slug((string) $report['region_name']) ?: 'region').'_'.$report['month'].'.'.$format;

        if ($format === 'xlsx') {
            return Excel::download(new TitledReportExport($result, $generatedAt), $filename);
        }

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('exports.report-pdf', ['report' => $result, 'generatedAt' => $generatedAt])->render());
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
