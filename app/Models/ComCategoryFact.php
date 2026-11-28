<?php

namespace App\Models;

use App\Models\Concerns\ImmutableCommercialRow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One district and service category code of one upload.
 * Immutable; written only by BillingUploadService (docs/23-module-commercial.md).
 */
class ComCategoryFact extends Model
{
    use ImmutableCommercialRow;

    public $timestamps = false;

    protected $table = 'com_category_facts';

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
