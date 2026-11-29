<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One monthly Commercial target (docs/23-module-commercial.md section 2.2): a district, a group (private | mda), a KPI (sales |
 * billing | collection) and a year. The value is the target of EVERY month of that year. Sales in `monthly_m3`
 * (decimal(15,3) string), billing and collection in `monthly_pesewas`. A blank target has no row. Written only by
 * App\Services\Commercial\TargetService.
 */
class ComDistrictMonthlyTarget extends Model
{
    protected $table = 'com_district_monthly_targets';

    protected $fillable = ['region_id', 'district_id', 'segment', 'kpi', 'year', 'monthly_m3', 'monthly_pesewas', 'created_by_user_id', 'updated_by_user_id'];

    protected $casts = [
        'year' => 'integer',
        'monthly_pesewas' => 'integer',
    ];

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }
}
