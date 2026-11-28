<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The yearly Private targets of one district (docs/23-module-commercial.md): sales in m3 (decimal(15,3) string), billing and
 * collection in pesewas. A NULL is "no target" (never 0). Written only by TargetService.
 */
class ComTarget extends Model
{
    protected $table = 'com_targets';

    protected $fillable = ['region_id', 'district_id', 'year', 'sales_m3', 'billing_pesewas', 'collection_pesewas', 'updated_by_user_id'];

    protected $casts = [
        'year' => 'integer',
        'billing_pesewas' => 'integer',
        'collection_pesewas' => 'integer',
    ];

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }
}
