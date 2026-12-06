<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Services\Agent\AgentAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** UAC > Assistant settings (docs/24-agent-platform.md): agent.manage only (route, here and the component). */
class AgentSettingsController extends Controller
{
    public function __invoke(Request $request, AgentAccess $access): View
    {
        abort_unless($access->mayManage($request->user()), 403);

        return view('agent.settings');
    }
}
