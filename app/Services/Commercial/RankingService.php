<?php

namespace App\Services\Commercial;

use App\Models\Region;
use App\Models\User;

/**
 * "Where you stand" (docs/23-module-commercial.md section 5.4): the districts of the viewer's region ranked on Private
 * efficiency for sales, billing and collection, one month.
 *
 * rankingPeers() is the ONE deliberate exception to district scoping: a district user sees the peer districts of their own
 * region (CommercialScope::peerDistricts()), and gets ONLY name, actual, target, efficiency and rank of the three KPIs
 * (plus whether the row is their own district). Never routes, balances, categories, customers or anything else.
 *
 * Ranking: highest efficiency first; ties share a rank (1, 2, 2, 4); a district with no target is shown by its actual only,
 * after the ranked ones, without a rank.
 */
class RankingService
{
    public const COLUMNS = ['name', 'actual', 'target', 'efficiency', 'rank', 'is_you'];

    public function __construct(
        protected CommercialScope $scope,
        protected CommercialKpiService $kpi,
    ) {}

    /**
     * @return array{month: string, region_name: string|null, kpis: array<string, array{rows: list<array{name: string, actual: string|int|null, target: string|int|null, efficiency: float|null, rank: int|null, is_you: bool}>, sentence: string|null, unranked: int}>}
     */
    public function rankingPeers(User $user, string $month, int|string|null $region = null): array
    {
        $peers = $this->scope->peerDistricts($user, $region)->orderBy('district_name')->get(['districts.id', 'districts.district_name', 'districts.region_id']);
        $regionId = (int) ($peers->first()?->region_id ?? 0);
        $own = $this->scope->ownDistrictId($user);

        if ($peers->isEmpty()) {
            return ['month' => $month, 'region_name' => null, 'kpis' => []];
        }

        $payload = $this->kpi->peerKpis($regionId, $peers->pluck('district_name', 'id')->all(), $month);
        $kpis = [];

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $rows = [];

            foreach ($payload['districts'] as $row) {
                $values = $row['kpis'][$key];
                $rows[] = [
                    'name' => $row['name'],
                    'actual' => $values['actual'],
                    'target' => $values['target'],
                    'efficiency' => $values['efficiency'],
                    'rank' => null,
                    'is_you' => $own !== null && (int) $row['district_id'] === $own,
                ];
            }

            usort($rows, function ($a, $b) {
                if ($a['efficiency'] === null || $b['efficiency'] === null) {
                    return [$a['efficiency'] === null, $a['name']] <=> [$b['efficiency'] === null, $b['name']];
                }

                return [$b['efficiency'], $a['name']] <=> [$a['efficiency'], $b['name']];
            });

            $rank = 0;
            $previous = null;

            foreach ($rows as $i => &$row) {
                if ($row['efficiency'] === null) {
                    continue;
                }

                if ($row['efficiency'] !== $previous) {
                    $rank = $i + 1;
                    $previous = $row['efficiency'];
                }

                $row['rank'] = $rank;
            }
            unset($row);

            $ranked = count(array_filter($rows, fn ($row) => $row['rank'] !== null));
            $mine = collect($rows)->firstWhere('is_you', true);

            $kpis[$key] = [
                'rows' => array_map(fn ($row) => array_intersect_key($row, array_flip(self::COLUMNS)), $rows),
                'unranked' => count($rows) - $ranked,
                'sentence' => $mine
                    ? ($mine['rank'] !== null
                        ? 'You are '.$this->ordinal($mine['rank']).' of '.$ranked.' on '.strtolower($label).'.'
                        : 'Your district has no '.strtolower($label).' target this year, so it is shown by its actual only.')
                    : null,
            ];
        }

        return ['month' => $month, 'region_name' => Region::query()->whereKey($regionId)->value('region_name'), 'kpis' => $kpis];
    }

    public function ordinal(int $n): string
    {
        $suffix = in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');

        return $n.$suffix;
    }
}
