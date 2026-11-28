<?php

namespace App\Models;

use App\Models\Concerns\ImmutableCommercialRow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One route (district + code, never the code alone) and segment of one upload: the month's figures, so the KPI screens never scan the customer rows.
 * Immutable; written only by BillingUploadService (docs/23-module-commercial.md).
 */
class ComRouteFact extends Model
{
    use ImmutableCommercialRow;

    public $timestamps = false;

    protected $table = 'com_route_facts';

    protected $guarded = ['*'];

    protected $casts = [
        'period_month' => 'date',
    ];

    public function upload(): BelongsTo
    {
        return $this->belongsTo(ComUpload::class, 'upload_id');
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }
}
