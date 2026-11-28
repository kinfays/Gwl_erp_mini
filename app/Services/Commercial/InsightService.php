<?php

namespace App\Services\Commercial;

use App\Models\User;

/**
 * "Things to look at" on the Overview (docs/23-module-commercial.md): a short list of plain sentences, each linking to the
 * page that lists it. Built ONLY from the overview payload of CommercialKpiService (so it never sees a customer) and the
 * viewer's own reach; no figure is worked out here.
 */
class InsightService
{
    public const MAX_ITEMS = 7;

    public function __construct(protected CommercialScope $scope) {}

    /**
     * @return list<array{tone: string, text: string, route: string, params: array}>
     */
    public function thingsToLookAt(User $user, array $overview): array
    {
        if (empty($overview['districts']) || ! ($overview['uploaded'] ?? false)) {
            return [];
        }

        $month = $overview['month'];
        $items = [];

        if ($overview['gap_before'] ?? false) {
            $items[] = ['tone' => 'info', 'text' => 'The month before '.Period::label(Period::fromKey($month)).' was not uploaded, so the arrows compare with '.Period::label(Period::fromKey($overview['previous_month'])).'.', 'route' => 'commercial.trends', 'params' => ['month' => $month]];
        }

        foreach ($overview['districts'] as $row) {
            if (! $row['has_figures']) {
                $items[] = ['tone' => 'warning', 'text' => $row['name'].' has no figures this month.', 'route' => 'commercial.district', 'params' => ['district' => $row['district_id'], 'month' => $month]];

                continue;
            }

            if ($overview['has_targets']) {
                $missing = collect($row['kpis'])->filter(fn ($kpi) => $kpi['annual'] === null)->keys();

                if ($missing->isNotEmpty()) {
                    $items[] = ['tone' => 'info', 'text' => $row['name'].' has no '.$missing->map(fn ($k) => strtolower(CommercialKpiService::KPIS[$k]))->join(', ', ' or ').' target for '.substr($month, 0, 4).', so it has no efficiency.', 'route' => $this->scope->mayManageTargets($user) ? 'commercial.targets' : 'commercial.district', 'params' => $this->scope->mayManageTargets($user) ? ['year' => substr($month, 0, 4)] : ['district' => $row['district_id'], 'month' => $month]];
                }

                foreach ($row['kpis'] as $kpi => $values) {
                    if ($values['efficiency'] !== null && $values['efficiency'] < 85) {
                        $items[] = ['tone' => 'danger', 'text' => $row['name'].' reached '.Format::percent($values['efficiency'], 0).' of its '.strtolower(CommercialKpiService::KPIS[$kpi]).' target.', 'route' => 'commercial.district', 'params' => ['district' => $row['district_id'], 'month' => $month]];
                    }
                }
            }

            if ($row['collection_ratio'] !== null && $row['collection_ratio'] < 0.9) {
                $items[] = ['tone' => 'warning', 'text' => $row['name'].': '.app(CommercialKpiService::class)->collectionRatioSentence($row['collection_ratio']).'.', 'route' => 'commercial.district', 'params' => ['district' => $row['district_id'], 'month' => $month]];
            }

            if ($row['unbilled_share'] !== null && $row['unbilled_share'] >= 5) {
                $items[] = ['tone' => 'warning', 'text' => Format::percent($row['unbilled_share'], 0).' of '.$row['name'].'\'s customers were not billed this month.', 'route' => 'commercial.trends', 'params' => ['month' => $month]];
            }

            if ($row['estimated_share'] !== null && $row['estimated_share'] >= 10) {
                $items[] = ['tone' => 'warning', 'text' => Format::percent($row['estimated_share'], 0).' of '.$row['name'].'\'s bills were estimated.', 'route' => 'commercial.trends', 'params' => ['month' => $month]];
            }
        }

        $disconnected = collect($overview['districts'])->sum(fn ($row) => $row['figures']['disconnected'] ?? 0);

        if ($disconnected > 0 && $this->scope->seesCustomers($user)) {
            $items[] = ['tone' => 'info', 'text' => number_format($disconnected).' disconnected '.($disconnected === 1 ? 'account is' : 'accounts are').' on the books: see which still owe.', 'route' => 'commercial.debtors', 'params' => ['month' => $month, 'list' => 'disconnected']];
        }

        $order = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($items, fn ($a, $b) => $order[$a['tone']] <=> $order[$b['tone']]);

        return array_slice($items, 0, self::MAX_ITEMS);
    }
}
