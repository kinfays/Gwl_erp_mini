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
     * "Things to look at" of one month as the Overview shows them: the overview of the group on screen (passed in when the
     * caller already has it), the MDAs line and the NRW lines. The Overview screen and the Commercial assistant both call it,
     * so the composition is written once.
     *
     * @return list<array{tone: string, text: string, route: string, params: array}>
     */
    public function forOverview(User $user, string $month, string $segment, int|string|null $region = null, ?array $overview = null): array
    {
        $kpi = app(CommercialKpiService::class);
        $overview ??= $kpi->overview($user, $month, $segment, $region);
        $mda = $kpi->overview($user, $month, Vocabulary::MDA, $region);

        return $this->thingsToLookAt($user, $overview, $mda, app(NrwService::class)->insights($user, $month, $region));
    }

    /**
     * $nrw: the NRW lines of the month, already worded by NrwService::insights() (it decides whether the viewer gets any).
     *
     * @return list<array{tone: string, text: string, route: string, params: array}>
     */
    public function thingsToLookAt(User $user, array $overview, ?array $mda = null, array $nrw = []): array
    {
        if (empty($overview['districts']) || ! ($overview['uploaded'] ?? false)) {
            return [];
        }

        $month = $overview['month'];
        $items = [];

        // Government (MDAs, CategoryGroups) typically owe a lot and pay little: always said, whatever group is on screen.
        $mdaTotal = $mda['total'] ?? null;

        if ($mdaTotal && ($mdaTotal['has_figures'] ?? false) && ($mdaTotal['figures']['owed'] ?? 0) > 0) {
            $f = $mdaTotal['figures'];
            $items[] = [
                'tone' => $mdaTotal['collection_ratio'] !== null && $mdaTotal['collection_ratio'] < 0.5 ? 'danger' : 'warning',
                'text' => 'Government (MDAs) have '.Format::kpi('billing', $f['owed'], true).' in '.Vocabulary::TOTAL_ARREARS.' and paid '.Format::kpi('collection', $f['collection'], true).' this month'
                    .($mdaTotal['collection_ratio'] !== null ? ' ('.app(CommercialKpiService::class)->collectionRatioSentence($mdaTotal['collection_ratio']).').' : '.'),
                'route' => $this->scope->seesCustomers($user) ? 'commercial.debtors' : 'commercial.trends',
                'params' => ['month' => $month, 'segment' => Vocabulary::MDA],
            ];
        }

        if ($overview['gap_before'] ?? false) {
            $items[] = ['tone' => 'info', 'text' => 'The month before '.Period::label(Period::fromKey($month)).' was not uploaded, so the arrows compare with '.Period::label(Period::fromKey($overview['previous_month'])).'.', 'route' => 'commercial.trends', 'params' => ['month' => $month]];
        }

        $manages = $this->scope->mayManageTargets($user);
        $segment = $overview['segment'] ?? Vocabulary::PRIVATE;
        $group = $segment === Vocabulary::ALL ? 'Total (Private + Government)' : Vocabulary::segmentLabel($segment);

        if (($overview['has_targets'] ?? false) && ! ($overview['targets_set'] ?? false)) {
            $items[] = ['tone' => 'info', 'text' => 'Targets for '.$overview['year'].' have not been set yet ('.$group.'), so there is no efficiency.', 'route' => 'commercial.targets', 'params' => ['year' => $overview['year']]];
        }

        foreach ($overview['districts'] as $row) {
            if (! $row['has_figures']) {
                $items[] = ['tone' => 'warning', 'text' => $row['name'].' has no figures this month.', 'route' => 'commercial.district', 'params' => ['district' => $row['district_id'], 'month' => $month]];

                continue;
            }

            if ($overview['has_targets'] && $overview['targets_set']) {
                $missing = collect($row['kpis'])->filter(fn ($kpi) => $kpi['target'] === null)->keys();

                if ($missing->isNotEmpty()) {
                    $items[] = ['tone' => 'info', 'text' => $row['name'].' has no '.$group.' '.$missing->map(fn ($k) => strtolower(CommercialKpiService::KPIS[$k]))->join(', ', ' or ').' target for '.$overview['year'].', so it has no efficiency.', 'route' => $manages ? 'commercial.targets' : 'commercial.district', 'params' => $manages ? ['year' => $overview['year']] : ['district' => $row['district_id'], 'month' => $month]];
                }

                foreach ($row['kpis'] as $kpi => $values) {
                    if ($values['efficiency'] !== null && $values['efficiency'] < 85) {
                        $items[] = ['tone' => 'danger', 'text' => $row['name'].' reached '.Format::percent($values['efficiency'], 0).' of its '.$group.' '.strtolower(CommercialKpiService::KPIS[$kpi]).' target.', 'route' => 'commercial.district', 'params' => ['district' => $row['district_id'], 'month' => $month, 'segment' => $overview['segment']]];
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
                $items[] = ['tone' => 'warning', 'text' => Format::percent($row['estimated_share'], 0).' of '.$row['name'].'\'s bills were billed on an estimate (either estimate).', 'route' => 'commercial.trends', 'params' => ['month' => $month]];
            }
        }

        $disconnected = collect($overview['districts'])->sum(fn ($row) => $row['figures']['disconnected'] ?? 0);

        if ($disconnected > 0 && $this->scope->seesCustomers($user)) {
            $items[] = ['tone' => 'info', 'text' => number_format($disconnected).' disconnected '.($disconnected === 1 ? 'account is' : 'accounts are').' on the books: see which still owe.', 'route' => 'commercial.debtors', 'params' => ['month' => $month, 'list' => 'disconnected']];
        }

        array_push($items, ...$nrw);

        $order = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($items, fn ($a, $b) => $order[$a['tone']] <=> $order[$b['tone']]);

        return array_slice($items, 0, self::MAX_ITEMS);
    }
}
