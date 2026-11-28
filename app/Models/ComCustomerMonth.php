<?php

namespace App\Models;

use App\Models\Concerns\ImmutableCommercialRow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One account in one upload (a read-only snapshot of the month's file). Money in pesewas, volumes and readings decimal(15,3). Read only through CommercialScope::customers(), which applies the district reach AND commercial.view_customers.
 * Immutable; written only by BillingUploadService (docs/23-module-commercial.md).
 */
class ComCustomerMonth extends Model
{
    use ImmutableCommercialRow;

    public $timestamps = false;

    protected $table = 'com_customer_months';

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
