<?php

namespace App\Services\Commercial;

use App\Models\Region;
use App\Models\User;

/**
 * "Where you stand" (docs/23-module-commercial.md section 5.4): the districts of the viewer's region ranked on the efficiency
 * of one group (Private by default, Government, or Total = Private + Government) for sales, billing and collection, one
 * month.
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

    /** The groups a ranking can be on; the key is the request value, `all` is the Total (Private + Government). */
    public const GROUPS = [Vocabulary::PRIVATE => 'Private', Vocabulary::MDA => 'Government', Vocabulary::ALL => 'Total'];

    /** A request value -> one of GROUPS (anything else, and Others, is Private). */
    public static function group(?string $value): string
    {
        $value = Vocabulary::segment($value);

        return array_key_exists($value, self::GROUPS) ? $value : Vocabulary::PRIVATE;
    }

    public function __construct(
        protected CommercialScope $scope,
        protected CommercialKpiService $kpi,
    ) {}

    /**
     * One month, or with `$from` (a 'Y-m' before `$month`) the period of uploaded months from..month (the Dashboard): the
     * same rows, the same pinned COLUMNS, the same sorting, ties and group rule; only the figures are summed over the period
     * (CommercialKpiService::peerPeriodKpis()). peerDistricts() is still asked once, here.
     *
     * @return array{month: string, from: string|null, group: string, region_name: string|null, kpis: array<string, array{rows: list<array{name: string, actual: string|int|null, target: string|int|null, efficiency: float|null, rank: int|null, is_you: bool}>, sentence: string|null, unranked: int}>}
     */
    public function rankingPeers(User $user, string $month, int|string|null $region = null, ?string $group = null, ?string $from = null): array
    {
        $group = self::group($group);
        $from = Period::fromKey($from) && $from < $month ? $from : null;
        $peers = $this->scope->peerDistricts($user, $region)->orderBy('district_name')->get(['districts.id', 'districts.district_name', 'districts.region_id']);
        $regionId = (int) ($peers->first()?->region_id ?? 0);
        $own = $this->scope->ownDistrictId($user);

        if ($peers->isEmpty()) {
            return ['month' => $month, 'from' => $from, 'group' => $group, 'region_name' => null, 'kpis' => []];
        }

        $names = $peers->pluck('district_name', 'id')->all();
        $payload = $from === null
            ? $this->kpi->peerKpis($regionId, $names, $month, $group)
            : $this->kpi->peerPeriodKpis($regionId, $names, $this->kpi->liveMonthsBetween($regionId, $from, $month), $group);
        $kpis = [];

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $rows = [];

            foreach ($payload['districts'] as $row) {
                $values = $row['kpis'][$key];
                $rows[] = [
                    'name' => $row['name'],
                    // The Total ranking shows Private + Government, the figure its efficiency is measured on.
                    'actual' => $group === Vocabulary::ALL ? $values['measured'] : $values['actual'],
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
                        : 'Your district has no '.self::GROUPS[$group].' '.strtolower($label).' target this year, so it is shown by its actual only.')
                    : null,
            ];
        }

        return ['month' => $month, 'from' => $from, 'group' => $group, 'region_name' => Region::query()->whereKey($regionId)->value('region_name'), 'kpis' => $kpis];
    }

    public function ordinal(int $n): string
    {
        $suffix = in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');

        return $n.$suffix;
    }
}
