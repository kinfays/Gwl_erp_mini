<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\District;
use App\Models\User;
use App\Services\Agent\Contracts\AgentTool;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\Format;
use App\Services\Commercial\Period;
use App\Services\Commercial\RankingService;
use App\Services\Commercial\Vocabulary;

/**
 * The shared part of the Commercial assistant's tools (docs/24-agent-platform.md, Commercial). It holds no rule and works out
 * no figure: reach comes from CommercialScope (out of reach = 404, which the orchestrator turns into "not_available"), the
 * region and month from CommercialKpiService::context()/monthFor(), and every value is only WRITTEN here, through the module's
 * own Format helpers, so the model never converts pesewas or rounds a figure itself.
 */
abstract class CommercialTool implements AgentTool
{
    public const MONTH_PATTERN = '^20[0-9]{2}-(0[1-9]|1[0-2])$';

    public function __construct(
        protected CommercialScope $scope,
        protected CommercialKpiService $kpi,
    ) {}

    // ------------------------------------------------------------------ arguments

    protected function monthSchema(string $what = 'The month, as YYYY-MM. Leave it out for the latest uploaded month.'): array
    {
        return ['type' => 'string', 'pattern' => self::MONTH_PATTERN, 'description' => $what];
    }

    protected function segmentSchema(): array
    {
        return [
            'type' => 'string',
            'enum' => [Vocabulary::PRIVATE, Vocabulary::MDA, Vocabulary::ALL],
            'description' => 'Customer group: private (default), mda (Government) or all (Private + Government).',
        ];
    }

    protected function regionSchema(): array
    {
        return ['type' => 'integer', 'description' => 'A region id from get_my_scope. Only for people who read several regions; leave it out otherwise.'];
    }

    protected function districtSchema(string $what = 'A district id from get_my_scope.'): array
    {
        return ['type' => 'integer', 'description' => $what];
    }

    protected function monthRule(): array
    {
        return ['nullable', 'string', 'regex:/'.self::MONTH_PATTERN.'/'];
    }

    protected function idRule(): array
    {
        return ['nullable', 'integer', 'min:1'];
    }

    protected function segmentRule(): array
    {
        return ['nullable', 'string', 'in:'.Vocabulary::PRIVATE.','.Vocabulary::MDA.','.Vocabulary::ALL];
    }

    protected function segment(array $arguments): string
    {
        return Vocabulary::segment($arguments['segment'] ?? Vocabulary::PRIVATE);
    }

    // ------------------------------------------------------------------ reach

    /**
     * A district inside the person's reach, or 404 (never a widening: CommercialScope decides). Public because the report slots
     * (Commercial\Agent\Slots) use the same rule.
     */
    public function district(User $user, int|string|null $id): ?District
    {
        if (! $id) {
            return null;
        }

        $district = $this->scope->districts($user)->whereKey((int) $id)->first();
        abort_unless($district, 404);

        return $district;
    }

    /**
     * The region and month a tool reads: the region of the district asked for, else the one picked (only honoured for people
     * who read several regions), else their own; the month asked for when it was uploaded, else the latest uploaded month.
     *
     * @return array{region_id: int|null, region_name: string|null, months: list<string>, month: string|null, note: string|null}
     */
    public function where(User $user, array $arguments, ?District $district = null): array
    {
        $context = $this->kpi->context($user, $district?->region_id ?? ($arguments['region_id'] ?? null));
        $asked = $arguments['month'] ?? null;
        $month = $this->kpi->monthFor($context, $asked);
        $note = match (true) {
            $month === null => 'Nothing has been uploaded for this region yet.',
            $asked !== null && $asked !== $month => 'The month asked for ('.self::monthLabel($asked).') has not been uploaded, so this is the latest uploaded month, '.self::monthLabel($month).'.',
            default => null,
        };

        return $context + ['month' => $month, 'note' => $note];
    }

    // ------------------------------------------------------------------ writing values (display only)

    public static function monthLabel(?string $key): ?string
    {
        $month = Period::fromKey($key);

        return $month ? Period::label($month) : null;
    }

    /** A KPI value with its unit ("12,345.00 m3", "GH¢ 1,234.56"), null for no figure. */
    public static function figure(string $kpi, string|int|null $value): ?string
    {
        return $value === null ? null : Format::kpi($kpi, $value);
    }

    public static function money(?int $pesewas): ?string
    {
        return $pesewas === null ? null : Format::kpi('billing', $pesewas);
    }

    public static function percent(?float $value): ?string
    {
        return $value === null ? null : Format::percent($value);
    }

    public static function ratio(?float $ratio): ?string
    {
        return $ratio === null ? null : Format::ratio($ratio);
    }

    public static function count(?int $value): ?string
    {
        return $value === null ? null : number_format($value);
    }

    /** Signed change in percent ("+4.2%", "-1.0%"), null without a comparison. */
    public static function change(?float $value): ?string
    {
        return $value === null ? null : ($value > 0 ? '+' : '').number_format($value, 1).'%';
    }

    /** The target of one KPI as written for the model: the value, or "no target". Null when the view has no targets. */
    protected static function target(string $kpi, string|int|null $value, bool $hasTargets): ?string
    {
        return ! $hasTargets ? null : ($value === null ? 'no target' : self::figure($kpi, $value));
    }

    protected static function efficiency(?float $value, string|int|null $target, bool $hasTargets): ?string
    {
        return ! $hasTargets ? null : ($target === null ? 'no target' : self::percent($value));
    }

    /**
     * One district (or total) row of CommercialKpiService::row(), written out. Customers and arrears are counts and totals
     * of the district, never an account.
     */
    protected function presentRow(array $row, bool $hasTargets, bool $detail = true): array
    {
        $kpis = [];

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $v = $row['kpis'][$key];
            $kpis[$key] = [
                'actual' => self::figure($key, $v['actual']),
                'monthly_target' => self::target($key, $v['target'], $hasTargets),
                'efficiency' => self::efficiency($v['efficiency'], $v['target'], $hasTargets),
            ];

            if ($detail) {
                $kpis[$key] += [
                    'previous_uploaded_month' => self::figure($key, $v['previous']),
                    'change_on_previous_month' => self::change($v['change']),
                    'year_to_date' => self::figure($key, $v['ytd_actual']),
                    'year_to_date_target' => self::target($key, $v['ytd_target'], $hasTargets),
                    'year_to_date_efficiency' => self::efficiency($v['ytd_efficiency'], $v['ytd_target'], $hasTargets),
                    'share_of_year_target' => self::efficiency($v['year_share'], $v['year_target'], $hasTargets),
                ];
            }
        }

        $figures = $row['figures'] ?? null;

        return [
            'district' => $row['name'],
            'district_id' => $row['district_id'] ?: null,
            'has_figures' => (bool) $row['has_figures'],
            'kpis' => $kpis,
            'collection_ratio' => self::ratio($row['collection_ratio']),
            'collection_ratio_meaning' => $row['collection_ratio'] === null ? null : $this->kpi->collectionRatioSentence($row['collection_ratio']),
            'customers' => $figures ? self::count($figures['accounts']) : null,
            'total_arrears' => $figures ? self::money($figures['owed']) : null,
            'accounts_in_arrears' => $figures ? self::count($figures['owing_accounts']) : null,
            'not_billed_share' => self::percent($row['unbilled_share']),
            'estimated_share' => self::percent($row['estimated_share']),
            'disconnected_accounts' => $figures ? self::count($figures['disconnected']) : null,
        ];
    }

    /** The allowlist of presentRow(). */
    protected static function rowFields(): array
    {
        $kpi = array_fill_keys([
            'actual', 'monthly_target', 'efficiency', 'previous_uploaded_month', 'change_on_previous_month', 'year_to_date',
            'year_to_date_target', 'year_to_date_efficiency', 'share_of_year_target',
        ], true);

        return [
            'district' => true, 'district_id' => true, 'has_figures' => true,
            'kpis' => ['sales' => $kpi, 'billing' => $kpi, 'collection' => $kpi],
            'collection_ratio' => true, 'collection_ratio_meaning' => true, 'customers' => true, 'total_arrears' => true,
            'accounts_in_arrears' => true, 'not_billed_share' => true, 'estimated_share' => true, 'disconnected_accounts' => true,
        ];
    }

    /**
     * RankingService::rankingPeers() written out: per KPI the pinned columns only (name, actual, target, efficiency, rank,
     * is_you), the sentence and how many districts are not ranked. Nothing about a peer is added.
     */
    protected function presentRanking(array $ranking): array
    {
        $group = $ranking['group'];
        $kpis = [];

        foreach ($ranking['kpis'] as $key => $block) {
            $kpis[$key] = [
                'rows' => array_map(fn (array $row) => [
                    'district' => $row['name'],
                    'actual' => self::figure($key, $row['actual']),
                    'monthly_target' => $row['target'] === null ? 'no target' : self::figure($key, $row['target']),
                    'efficiency' => $row['target'] === null ? 'no target' : self::percent($row['efficiency']),
                    'rank' => $row['rank'],
                    'is_you' => (bool) $row['is_you'],
                ], $block['rows']),
                'not_ranked' => (int) $block['unranked'],
                'your_position' => $block['sentence'],
            ];
        }

        return [
            'ranking_group' => RankingService::GROUPS[$group] ?? $group,
            'ranking_region' => $ranking['region_name'],
            'ranking_from' => self::monthLabel($ranking['from'] ?? null),
            'kpis' => $kpis,
        ];
    }

    protected static function rankingFields(): array
    {
        $block = [
            'rows' => ['*' => array_fill_keys(['district', 'actual', 'monthly_target', 'efficiency', 'rank', 'is_you'], true)],
            'not_ranked' => true,
            'your_position' => true,
        ];

        return [
            'ranking_group' => true,
            'ranking_region' => true,
            'ranking_from' => true,
            'kpis' => ['sales' => $block, 'billing' => $block, 'collection' => $block],
        ];
    }

    /** The fields every answer carries: where the figures come from. */
    protected static function placeFields(): array
    {
        return ['region' => true, 'month' => true, 'month_key' => true, 'group' => true, 'note' => true];
    }

    protected function place(array $where, ?string $segment = null): array
    {
        return [
            'region' => $where['region_name'],
            'month' => self::monthLabel($where['month']),
            'month_key' => $where['month'],
            'group' => $segment ? Vocabulary::segmentLabel($segment).($segment === Vocabulary::ALL ? ' (Private + Government)' : '') : null,
            'note' => $where['note'],
        ];
    }
}
