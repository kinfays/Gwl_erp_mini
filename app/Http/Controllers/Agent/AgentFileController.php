<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Services\Agent\Reports\AgentReportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one download of an assistant report file (docs/24-agent-platform.md, Reports). The route is signed (the link ends when
 * the file expires); AgentReportService::download() then checks the owner and the token (404 otherwise), asks AgentAccess
 * (403 when the assistant was switched off) and hands the file out once (410 after that, or once it expired).
 */
class AgentFileController extends Controller
{
    public function __invoke(Request $request, int $file, AgentReportService $reports): Response
    {
        $download = $reports->download($request->user(), $file, (string) $request->query('token', ''));

        return response($download['bytes'], 200, [
            'Content-Type' => $download['mime'],
            'Content-Disposition' => 'attachment; filename="'.$download['name'].'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
