<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\District;
use App\Models\User;
use App\Services\Agent\Contracts\DocumentSlot;
use App\Services\Commercial\Agent\Tools\CommercialTool;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\Vocabulary;

/**
 * The shared part of the Commercial report slots (docs/24-agent-platform.md, Reports; docs/23-module-commercial.md). A slot
 * holds no rule and works out no figure: reach and the region/month come from the same code as the assistant's tools
 * (CommercialTool::district()/where(), i.e. CommercialScope and CommercialKpiService), the figures from the module's services
 * (mostly through the tools' own run(), so a file shows exactly what the assistant was told), and every value is written by
 * the module's Format helpers. Only charts get plain numbers, and those come from Money::cell() / the services' own floats.
 */
abstract class CommercialSlot implements DocumentSlot
{
    public const COLOURS = ['billing' => '#1f5fa8', 'collection' => '#d9770b', 'arrears' => '#b91c1c', 'efficiency' => '#0f766e'];

    public function __construct(
        protected CommercialScope $scope,
        protected GetMyScope $place,
    ) {}

    public function availableTo(User $user): bool
    {
        return $this->scope->canRead($user);
    }

    /** month, segment, district_id, region_id: the arguments most slots take. */
    protected function placeSchema(bool $district = true, bool $segment = true): array
    {
        $schema = [
            'month' => ['type' => 'string', 'pattern' => CommercialTool::MONTH_PATTERN, 'description' => 'YYYY-MM; latest uploaded month when left out.'],
            'region_id' => ['type' => 'integer', 'description' => 'Only for people who read several regions.'],
        ];

        if ($district) {
            $schema['district_id'] = ['type' => 'integer', 'description' => 'A district id from get_my_scope; the whole reach when left out.'];
        }

        if ($segment) {
            $schema['segment'] = ['type' => 'string', 'enum' => [Vocabulary::PRIVATE, Vocabulary::MDA, Vocabulary::ALL]];
        }

        return $schema;
    }

    protected function placeRules(bool $district = true, bool $segment = true): array
    {
        $rules = [
            'month' => ['nullable', 'string', 'regex:/'.CommercialTool::MONTH_PATTERN.'/'],
            'region_id' => ['nullable', 'integer', 'min:1'],
        ];

        if ($district) {
            $rules['district_id'] = ['nullable', 'integer', 'min:1'];
        }

        if ($segment) {
            $rules['segment'] = ['nullable', 'string', 'in:'.Vocabulary::PRIVATE.','.Vocabulary::MDA.','.Vocabulary::ALL];
        }

        return $rules;
    }

    /** @return array{0: ?District, 1: array} the district (404 outside the reach) and the region/month (CommercialTool::where()). */
    protected function locate(User $user, array $arguments): array
    {
        $district = $this->place->district($user, $arguments['district_id'] ?? null);

        return [$district, $this->place->where($user, $arguments, $district)];
    }

    protected function segment(array $arguments): string
    {
        return Vocabulary::segment($arguments['segment'] ?? Vocabulary::PRIVATE);
    }

    /** "Amasaman, July 2026, Private" (what a block is about, for its title). */
    protected function about(?District $district, array $where, ?string $segment = null): string
    {
        return implode(', ', array_filter([
            $district?->district_name ?? $where['region_name'] ?? null,
            CommercialTool::monthLabel($where['month'] ?? null),
            $segment ? Vocabulary::segmentLabel($segment) : null,
        ]));
    }

    /** A block with nothing in it (nothing uploaded yet). */
    protected function nothing(string $title, array $where): array
    {
        return ['title' => $title, 'kind' => 'table', 'columns' => [], 'rows' => [], 'notes' => [$where['note'] ?? 'Nothing to show.'], 'row_count' => 0];
    }
}
