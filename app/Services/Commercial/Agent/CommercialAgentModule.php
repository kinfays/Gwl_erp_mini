<?php

namespace App\Services\Commercial\Agent;

use App\Models\Permission;
use App\Models\User;
use App\Services\Agent\Contracts\AgentModule;
use App\Services\Commercial\Agent\Slots\ArrearsByAgeChart;
use App\Services\Commercial\Agent\Slots\BillingVsCollectionChart;
use App\Services\Commercial\Agent\Slots\CategoryBreakdownTable;
use App\Services\Commercial\Agent\Slots\DistrictKpisTable;
use App\Services\Commercial\Agent\Slots\EfficiencyByDistrictChart;
use App\Services\Commercial\Agent\Slots\ForecastTable;
use App\Services\Commercial\Agent\Slots\KpiCards;
use App\Services\Commercial\Agent\Slots\RoutesNeedingAttentionTable;
use App\Services\Commercial\Agent\Slots\TopPrivateDebtorsTable;
use App\Services\Commercial\Agent\Tools\GetArrearsSummary;
use App\Services\Commercial\Agent\Tools\GetDistrictComparison;
use App\Services\Commercial\Agent\Tools\GetDistrictKpis;
use App\Services\Commercial\Agent\Tools\GetFlags;
use App\Services\Commercial\Agent\Tools\GetForecast;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\Agent\Tools\GetNrw;
use App\Services\Commercial\Agent\Tools\GetRankings;
use App\Services\Commercial\Agent\Tools\GetTrends;
use App\Services\Commercial\Agent\Tools\GetUploadStatus;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\NrwService;

/**
 * The Commercial assistant (docs/24-agent-platform.md, Commercial; docs/23-module-commercial.md). Read-only: every tool calls
 * one existing Commercial service, which applies CommercialScope, and returns totals written the way the module writes them.
 * No tool reads or returns a customer's name, account number or meter number.
 */
class CommercialAgentModule implements AgentModule
{
    public const SLUG = 'commercial';

    public function __construct(protected CommercialScope $scope) {}

    public function slug(): string
    {
        return self::SLUG;
    }

    public function label(): string
    {
        return 'Commercial';
    }

    public function usePermission(): string
    {
        return 'commercial.use_agent';
    }

    public function deployFlags(): array
    {
        return ['gwl.commercial_module_enabled', 'gwl.commercial_agent_enabled'];
    }

    public function userMayUse(User $user): bool
    {
        if (! $this->scope->can($user, $this->usePermission())) {
            return false;
        }

        if (! $user->hasRoles('super_admin') && ! in_array(Permission::MODULE_COMMERCIAL, $user->getAccessibleModules(), true)) {
            return false;
        }

        return $this->scope->canRead($user);
    }

    public function tools(User $user): array
    {
        $tools = [
            app(GetMyScope::class),
            app(GetDistrictKpis::class),
            app(GetDistrictComparison::class),
            app(GetRankings::class),
            app(GetTrends::class),
            app(GetFlags::class),
            app(GetUploadStatus::class),
            app(GetForecast::class),
        ];

        if ($this->scope->seesCustomers($user)) {
            $tools[] = app(GetArrearsSummary::class);
        }

        if (NrwService::enabled() && $this->scope->can($user, 'commercial.view_nrw')) {
            $tools[] = app(GetNrw::class);
        }

        return $tools;
    }

    public function systemPromptAddendum(): string
    {
        return <<<'TEXT'
About Commercial (Ghana Water Limited):
- The figures come from each region's monthly "Detailed Billing Report" upload. A month that is not uploaded has no figures; say so.
- Sales are in m3; billing and collection in GH¢. Collection is Total Payments (paid this month + previous month payment + offset payment). A month marked "collection partial" was read before all payment parts were kept: say its collection is incomplete.
- Customer groups: Private, Government (MDAs) and All. All is Private + Government. Some categories are "not counted" and are in no figure.
- Targets are one monthly value per district, group and KPI for the year. Efficiency = actual against target. Without a target there is no efficiency: say "no target".
- The collection ratio compares collection with billing of the same month (above 100% means older bills were paid too).
- Total Arrears is the sum of balances above zero; credits are not netted off.
- A route is always a district name plus a 4-digit code; the same code in another district is a different route.
- People confined to one district see other districts only in the rankings (name, actual, target, efficiency, rank). Never suggest they can see more.
- NRW (non-revenue water) is indicative only and has no target.
- A forecast (get_forecast) is indicative, never a target: always say so, give its range and the months it used.
- For a report, a document or a file, use prepare_report: you write the headings and short text, the server fills in the figures, tables and charts. Customer details go into the file only.
- Start with get_my_scope when you need a district id, a region id or the uploaded months.
TEXT;
    }

    public function suggestedQuestions(User $user): array
    {
        $questions = $this->scope->level($user) === CommercialScope::DISTRICT
            ? [
                'How did my district do last month against its targets?',
                'Where does my district rank in the region on collection?',
                'Which of my routes need attention this month?',
            ]
            : [
                'Which districts missed their collection target last month?',
                'How did billing and collection move over the last six months?',
                'What should I look at first this month?',
                'What is the indicative billing and collection outlook for the next three months?',
            ];

        if ($this->scope->seesCustomers($user)) {
            $questions[] = 'How much of the arrears is over 180 days old?';
        }

        return $questions;
    }

    public function sensitiveFields(): array
    {
        return ['account_no', 'account_name', 'meter_no', 'service_address', 'route_reader', 'reader', 'cca'];
    }

    public function dataCategories(): array
    {
        return [
            'Sales, billing and collection totals per district and region, with monthly targets and efficiency',
            'Rankings of the districts of the person\'s own region (name, actual, target, efficiency, rank)',
            'Trends of those totals over up to 24 uploaded months',
            'Arrears totals by district, service category and days since payment, and the total of the largest debtors (holders of the customers permission only; never an account)',
            'Non-revenue water volumes per district, indicative (holders of the NRW permission only)',
            'An indicative billing and collection forecast per district or region, worked out by the Commercial module from those totals',
            'For a report file: its outline (headings, the titles of its tables and charts and how many rows each has); never the rows themselves',
            'Which months are uploaded',
            'Region, district and service category names, and route codes',
            'The questions the person types',
        ];
    }

    /** The report slots (docs/24-agent-platform.md, Reports); each one decides who may use it (DocumentSlot::availableTo()). */
    public function documentSlots(): array
    {
        return [
            app(KpiCards::class),
            app(BillingVsCollectionChart::class),
            app(EfficiencyByDistrictChart::class),
            app(ArrearsByAgeChart::class),
            app(DistrictKpisTable::class),
            app(RoutesNeedingAttentionTable::class),
            app(CategoryBreakdownTable::class),
            app(ForecastTable::class),
            app(TopPrivateDebtorsTable::class),
        ];
    }
}
