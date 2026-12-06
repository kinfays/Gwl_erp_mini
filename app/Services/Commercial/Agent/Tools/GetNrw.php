<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\NrwService;

/**
 * Non-revenue water (indicative) of the region's districts for one month, from NrwService::report() (the only NRW
 * calculation; supplied comes from Distribution through SupplyReader). Money (billed rate, value lost) only when the
 * service includes it for this person. Only offered while NRW is enabled and the person holds commercial.view_nrw.
 */
class GetNrw extends CommercialTool
{
    public function __construct(CommercialScope $scope, CommercialKpiService $kpi, protected NrwService $nrw)
    {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_nrw';
    }

    public function description(): string
    {
        return 'Non-revenue water (NRW) for one month, per district and for the region: volume supplied (from Distribution), volume billed (Private + Government), NRW in m3 and as a % of supply, billed per 100 m3 supplied, a status per district (OK, no supply entered, no billing, supply zero or negative, reading gap) and its reason. Always indicative. There is no NRW target. Only OK districts are in the region total.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['month' => $this->monthSchema(), 'region_id' => $this->regionSchema()], 'additionalProperties' => false];
    }

    public function rules(): array
    {
        return ['month' => $this->monthRule(), 'region_id' => $this->idRule()];
    }

    public function allowedFields(): array
    {
        $row = array_fill_keys([
            'district', 'status', 'reason', 'supplied', 'billed', 'nrw_volume', 'nrw_percent', 'billed_per_100_supplied',
            'negative_note', 'billed_rate_per_m3', 'value_lost', 'estimated_share',
        ], true);

        return [
            'region' => true, 'month' => true, 'month_key' => true, 'note' => true, 'indicative' => true,
            'rows' => ['*' => $row],
            'region_total' => $row + ['districts_in_total' => true, 'districts' => true],
            'status_counts' => ['*' => true],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        abort_unless(NrwService::enabled() && $this->scope->can($user, 'commercial.view_nrw'), 403);
        $asked = $arguments['month'] ?? null;
        $report = $this->nrw->report($user, NrwService::REACH_COMMERCIAL, $arguments['region_id'] ?? null, $asked);

        if (! $report['month']) {
            return ['region' => $report['region_name'], 'month' => null, 'month_key' => null, 'note' => 'There are no supply or billing months for this region yet.', 'indicative' => NrwService::INDICATIVE];
        }

        $total = $report['total'];

        return [
            'region' => $report['region_name'],
            'month' => self::monthLabel($report['month']),
            'month_key' => $report['month'],
            'note' => $asked !== null && $asked !== $report['month'] ? 'The month asked for has no supply or billing, so this is '.self::monthLabel($report['month']).'.' : null,
            'indicative' => NrwService::INDICATIVE,
            'rows' => array_map(fn (array $row) => ['district' => $row['name']] + $this->cell($row), $report['rows']),
            'region_total' => $total ? $this->cell($total) + [
                'districts_in_total' => $total['ok_count'] ?? null,
                'districts' => $total['count'] ?? null,
            ] : null,
            'status_counts' => collect($report['status_counts'])->mapWithKeys(fn ($count, $status) => [NrwService::STATUS_LABELS[$status] ?? $status => $count])->all(),
        ];
    }

    protected function cell(array $cell): array
    {
        $volume = fn ($value) => $value === null ? null : self::figure('sales', $value);

        return [
            'status' => NrwService::STATUS_LABELS[$cell['status']] ?? $cell['status'],
            'reason' => $cell['status'] === NrwService::OK ? null : (NrwService::STATUS_REASONS[$cell['status']] ?? null),
            'supplied' => $volume($cell['supplied_m3']),
            'billed' => $volume($cell['billed_m3']),
            'nrw_volume' => $volume($cell['nrw_m3']),
            'nrw_percent' => self::percent($cell['nrw_pct']),
            'billed_per_100_supplied' => $cell['billed_per_100_supplied'] === null ? null : number_format($cell['billed_per_100_supplied'], 1).' m3',
            'negative_note' => ($cell['negative'] ?? false) ? NrwService::NEGATIVE_NOTE : null,
            // Present only when NrwService left them in (it removes money for a viewer without commercial.view).
            'billed_rate_per_m3' => array_key_exists('billed_rate', $cell) ? self::money($cell['billed_rate']) : null,
            'value_lost' => array_key_exists('value_lost', $cell) ? self::money($cell['value_lost']) : null,
            'estimated_share' => array_key_exists('estimated_share', $cell) ? self::percent($cell['estimated_share']) : null,
        ];
    }
}
