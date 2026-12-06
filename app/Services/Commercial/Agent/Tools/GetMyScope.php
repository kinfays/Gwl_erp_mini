<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\NrwService;

/**
 * What this person reaches in Commercial: their level, region(s), districts (ids and names) and the uploaded months. The
 * model calls it first to learn the ids the other tools take. Nothing about the person themself (no name, no staff ID).
 */
class GetMyScope extends CommercialTool
{
    public function name(): string
    {
        return 'get_my_scope';
    }

    public function description(): string
    {
        return 'What the person can see in Commercial: their level (a district, a region, or several regions), the regions and districts they reach (with the ids the other tools take), the uploaded months, and which kinds of information are available to them. Call this first when you need an id or a month.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['region_id' => $this->regionSchema()], 'additionalProperties' => false];
    }

    public function rules(): array
    {
        return ['region_id' => $this->idRule()];
    }

    public function allowedFields(): array
    {
        return [
            'level' => true,
            'level_meaning' => true,
            'reads_several_regions' => true,
            'regions' => ['*' => ['region_id' => true, 'region' => true]],
            'region' => true,
            'region_id' => true,
            'districts' => ['*' => ['district_id' => true, 'district' => true]],
            'uploaded_months' => ['*' => ['month' => true, 'month_key' => true]],
            'latest_month' => true,
            'available' => array_fill_keys(['arrears', 'nrw', 'district_comparison'], true),
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $level = $this->scope->level($user);
        $context = $this->kpi->context($user, $arguments['region_id'] ?? null);
        $many = $this->scope->readsManyRegions($user);
        $districts = $context['region_id']
            ? $this->scope->districtsIn($user, $context['region_id'])->where('districts.region_id', $context['region_id'])->orderBy('district_name')->get(['districts.id', 'districts.district_name'])
            : collect();

        return [
            'level' => $level,
            'level_meaning' => match ($level) {
                CommercialScope::ALL => 'Every region (pick one with region_id).',
                CommercialScope::HEAD_OFFICE => $many ? 'Head Office, reading every region (pick one with region_id).' : 'Head Office, with no Commercial figures to read.',
                CommercialScope::REGION => 'Every commercial district of their own region.',
                CommercialScope::DISTRICT => 'Their own district only. Other districts of the region appear only in the rankings.',
                default => 'No Commercial figures.',
            },
            'reads_several_regions' => $many,
            'regions' => $many
                ? $this->scope->regions($user)->orderBy('region_name')->get(['regions.id', 'regions.region_name'])
                    ->map(fn ($region) => ['region_id' => (int) $region->id, 'region' => $region->region_name])->all()
                : [],
            'region' => $context['region_name'],
            'region_id' => $context['region_id'],
            'districts' => $districts->map(fn ($district) => ['district_id' => (int) $district->id, 'district' => $district->district_name])->all(),
            'uploaded_months' => array_map(fn ($key) => ['month' => self::monthLabel($key), 'month_key' => $key], array_slice($context['months'], 0, 24)),
            'latest_month' => self::monthLabel($context['months'][0] ?? null),
            'available' => [
                'arrears' => $this->scope->seesCustomers($user),
                'nrw' => NrwService::enabled() && $this->scope->can($user, 'commercial.view_nrw'),
                'district_comparison' => $level !== CommercialScope::DISTRICT,
            ],
        ];
    }
}
