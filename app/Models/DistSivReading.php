<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One month of Supply Input Volumes for one DISTRICT (docs/22-module-distribution.md): the meter at the start of the month
 * (initial_volume) and at its end (final_volume), in m3 to 3 decimals, kept as strings (decimal cast) and handled with bcmath.
 *
 * volume_supplied is NOT mass-assignable: it is written only by Services/Distribution/SivService, which works it out from the two
 * readings. Never compute it anywhere else (Blade, exports, counts). Rows are never deleted; a void keeps the row, frees the
 * month (live_period = NULL) and records who, when and why.
 */
class DistSivReading extends Model
{
    protected $table = 'dist_siv_readings';

    protected $fillable = [
        'region_id',
        'district_id',
        'period_month',
        'initial_volume',
        'final_volume',
        'recorded_by_user_id',
        'updated_by_user_id',
    ];

    protected $casts = [
        'period_month' => 'date',
        'live_period' => 'date',
        'initial_volume' => 'decimal:3',
        'final_volume' => 'decimal:3',
        'volume_supplied' => 'decimal:3',
        'lock_version' => 'integer',
        'voided_at' => 'datetime',
    ];

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('voided_at'));
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }
}
