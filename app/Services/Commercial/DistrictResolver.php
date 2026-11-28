<?php

namespace App\Services\Commercial;

use App\Models\District;
use App\Models\Region;
use Illuminate\Support\Collection;

/**
 * The ONE place a name written in the billing file is matched to an ERP region or district (docs/23-module-commercial.md
 * section 4). A district is looked for only among the commercial districts of the upload's own region
 * (CommercialScope::commercialDistricts()), in this order:
 *  1. the alias list `gwl.commercial_district_aliases` (env GWL_COMMERCIAL_DISTRICT_ALIASES, "FILE NAME=ERP name;...");
 *  2. the same name once normalised (upper case, punctuation and slashes as spaces, single spaces, a trailing "DISTRICT"
 *     dropped): file "DARKUMAN/GBAWE" = ERP "Darkuman/ Gbawe District";
 *  3. one PART of an ERP name written with a slash: file "KANESHIE" = ERP "Kaneshie/ Awudome District".
 * Exactly one match is required: none or several is reported (the upload is blocked with that message), never guessed.
 */
class DistrictResolver
{
    /** @var array<int, Collection<int, District>> */
    private array $candidates = [];

    public function __construct(protected CommercialScope $scope) {}

    public static function normalise(?string $name): string
    {
        $text = strtoupper(trim((string) $name));
        $text = str_replace('&', ' AND ', $text);
        $text = preg_replace('/[^A-Z0-9]+/', ' ', $text) ?? '';
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        $text = preg_replace('/\s+(DISTRICT|REGION)$/', '', $text) ?? $text;

        return trim($text);
    }

    /** The region a file says it is for ("REGION: ACCRA WEST"), or null when none (or several) match. */
    public function region(?string $fileName): ?Region
    {
        $key = self::normalise($fileName);

        if ($key === '') {
            return null;
        }

        $matches = Region::query()->get()->filter(fn (Region $region) => self::normalise($region->region_name) === $key);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * @return array{district: District|null, message: string|null}
     */
    public function district(int $regionId, string $fileName): array
    {
        $candidates = $this->candidatesFor($regionId);
        $key = self::normalise($fileName);

        $aliases = collect((array) config('gwl.commercial_district_aliases', []))
            ->mapWithKeys(fn ($target, $source) => [self::normalise((string) $source) => self::normalise((string) $target)]);

        if ($aliases->has($key)) {
            $aliased = $candidates->filter(fn (District $district) => self::normalise($district->district_name) === $aliases[$key]);

            return $this->one($aliased, $fileName, 'the alias set for it');
        }

        $exact = $candidates->filter(fn (District $district) => self::normalise($district->district_name) === $key);

        if ($exact->isNotEmpty()) {
            return $this->one($exact, $fileName, 'its name');
        }

        $byPart = $candidates->filter(function (District $district) use ($key) {
            $parts = preg_split('/[\/]/', (string) $district->district_name) ?: [];

            return count($parts) > 1 && collect($parts)->contains(fn (string $part) => self::normalise($part) === $key);
        });

        return $this->one($byPart, $fileName, 'part of its name');
    }

    /**
     * @param  Collection<int, District>  $matches
     * @return array{district: District|null, message: string|null}
     */
    private function one(Collection $matches, string $fileName, string $how): array
    {
        if ($matches->count() === 1) {
            return ['district' => $matches->first(), 'message' => null];
        }

        $name = mb_substr(trim($fileName), 0, 60);

        return $matches->isEmpty()
            ? ['district' => null, 'message' => "The district \"{$name}\" in the file does not match any district of this region. Ask ICT to add it as an alias (GWL_COMMERCIAL_DISTRICT_ALIASES) or to rename the ERP district."]
            : ['district' => null, 'message' => "The district \"{$name}\" in the file matches more than one district of this region by {$how}. Ask ICT to set an alias for it."];
    }

    /** @return Collection<int, District> */
    private function candidatesFor(int $regionId): Collection
    {
        return $this->candidates[$regionId] ??= $this->scope->commercialDistricts()
            ->where('districts.region_id', $regionId)
            ->get(['districts.id', 'districts.region_id', 'districts.district_name']);
    }
}
