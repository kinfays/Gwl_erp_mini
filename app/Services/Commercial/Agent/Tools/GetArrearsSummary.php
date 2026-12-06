<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\ArrearsAgeService;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;

/**
 * Arrears TOTALS (ArrearsAgeService::districtSummary() / categorySummary() / topShare()): per district or service category,
 * Total Arrears, accounts in arrears, credits, the amounts by days since the last payment, and how much the largest debtors
 * owe together. Never an account, a name or a number of an account. Only for holders of commercial.view_customers (the
 * module leaves the tool out otherwise, and the service scopes the rows).
 */
class GetArrearsSummary extends CommercialTool
{
    public const TOP_MAX = 100;

    public function __construct(CommercialScope $scope, CommercialKpiService $kpi, protected ArrearsAgeService $arrears)
    {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_arrears_summary';
    }

    public function description(): string
    {
        return 'Arrears totals for one month: per district (default) or per service category (by = category), the Total Arrears (balances above zero; credits are not netted), accounts in arrears, credits, the amount owed by days since the last payment (within 30, 31-60, 61-90, 91-180, over 180, never paid), accounts with no payment in 90 days, the average days since payment and months of bills owed, and how much the largest `top` debtors owe together and their share. Totals only: never an individual account.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'by' => ['type' => 'string', 'enum' => ['district', 'category'], 'description' => 'Group the totals by district (default) or by service category.'],
                'district_id' => $this->districtSchema('Optional district id from get_my_scope, to narrow to one district.'),
                'top' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::TOP_MAX, 'description' => 'How many of the largest debtors to total together (default 10).'],
                'month' => $this->monthSchema(),
                'segment' => $this->segmentSchema(),
                'region_id' => $this->regionSchema(),
            ],
            'additionalProperties' => false,
        ];
    }

    public function rules(): array
    {
        return [
            'by' => ['nullable', 'string', 'in:district,category'],
            'district_id' => $this->idRule(),
            'top' => ['nullable', 'integer', 'min:1', 'max:'.self::TOP_MAX],
            'month' => $this->monthRule(),
            'segment' => $this->segmentRule(),
            'region_id' => $this->idRule(),
        ];
    }

    public function allowedFields(): array
    {
        $bands = array_fill_keys(array_values(ArrearsAgeService::BANDS), ['owed' => true, 'accounts' => true]);
        $row = [
            'name' => true, 'total_arrears' => true, 'accounts_in_arrears' => true, 'credits' => true, 'by_days_since_payment' => $bands,
            'no_payment_in_90_days_accounts' => true, 'no_payment_in_90_days_owed' => true, 'average_days_since_payment' => true,
            'average_months_of_bills_owed' => true,
        ];

        return self::placeFields() + [
            'grouped_by' => true,
            'district' => true,
            'rows' => ['*' => $row],
            'total' => $row,
            'largest_debtors' => array_fill_keys(['how_many', 'owe_together', 'share_of_total_arrears', 'accounts_in_arrears'], true),
        ];
    }

    public function run(User $user, array $arguments): array
    {
        abort_unless($this->scope->seesCustomers($user), 403);
        $district = $this->district($user, $arguments['district_id'] ?? null);
        $where = $this->where($user, $arguments, $district);
        $segment = $this->segment($arguments);
        $by = ($arguments['by'] ?? 'district') === 'category' ? 'category' : 'district';

        if (! $where['month']) {
            return $this->place($where, $segment);
        }

        $summary = $by === 'category'
            ? $this->arrears->categorySummary($user, $where['month'], $segment, $district?->id, $where['region_id'])
            : $this->arrears->districtSummary($user, $where['month'], $segment, $district?->id, $where['region_id']);
        $top = $this->arrears->topShare($user, $where['month'], $segment, $district?->id, (int) ($arguments['top'] ?? 10), $where['region_id']);

        return $this->place($where, $segment) + [
            'grouped_by' => $by,
            'district' => $district?->district_name,
            'rows' => array_map(fn (array $row) => $this->presentSummary($row), $summary['districts']),
            'total' => $summary['total'] ? $this->presentSummary($summary['total']) : null,
            'largest_debtors' => $top['uploaded'] ? [
                'how_many' => $top['n'],
                'owe_together' => self::money($top['top_owed']),
                'share_of_total_arrears' => self::percent($top['share']),
                'accounts_in_arrears' => self::count($top['owing']),
            ] : null,
        ];
    }

    protected function presentSummary(array $row): array
    {
        $bands = [];

        foreach (ArrearsAgeService::BANDS as $key => $label) {
            $bands[$label] = ['owed' => self::money($row['bands'][$key]), 'accounts' => self::count($row['band_accounts'][$key])];
        }

        return [
            'name' => $row['name'],
            'total_arrears' => self::money($row['owed']),
            'accounts_in_arrears' => self::count($row['owing']),
            'credits' => self::money($row['credit']),
            'by_days_since_payment' => $bands,
            'no_payment_in_90_days_accounts' => self::count($row['no_payment_90']),
            'no_payment_in_90_days_owed' => self::money($row['no_payment_90_owed']),
            'average_days_since_payment' => $row['avg_days'] === null ? null : number_format($row['avg_days'], 0).' days',
            'average_months_of_bills_owed' => $row['avg_months_owed'] === null ? null : number_format($row['avg_months_owed'], 1).' months',
        ];
    }
}
