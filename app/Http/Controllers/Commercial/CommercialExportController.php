<?php

namespace App\Http\Controllers\Commercial;

use App\Exports\Shared\TitledReportExport;
use App\Http\Controllers\Concerns\EnforcesModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Services\Commercial\CommercialExportService;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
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

    public const CUSTOMER_REPORTS = ['debtors', 'new_customers'];

    public function download(Request $request, string $report, string $format, CommercialScope $scope, CommercialKpiService $kpi, CommercialExportService $exports): Response|RedirectResponse
    {
        abort_unless(config('gwl.commercial_module_enabled'), 404);
        $this->enforceModule($request, Permission::MODULE_COMMERCIAL);
        $user = $request->user();
        abort_unless($scope->mayExport($user), 403, 'You do not have permission to export Commercial figures.');

        $isCustomerList = in_array($report, self::CUSTOMER_REPORTS, true);
        abort_unless(in_array($format, ['xlsx', 'pdf'], true) && ! ($isCustomerList && $format === 'pdf'), 404);
        abort_if($isCustomerList && ! $scope->seesCustomers($user), 403, 'You do not have permission to export customer lists.');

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
            'debtors' => $exports->debtors($user, $month, $segment, $district, (string) $request->query('list', 'all'), (string) $request->query('search', '')),
            'new_customers' => $exports->newCustomers($user, $month, $segment, $district, (string) $request->query('window', 'month'), (string) $request->query('search', '')),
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
}
