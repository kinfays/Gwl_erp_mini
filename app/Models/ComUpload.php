<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Detailed Billing Report file: ONE month of ONE region (docs/23-module-commercial.md). Written only by BillingUploadService.
 *
 * Status: queued (waiting for the queue worker) -> processing (being read) -> pending (read: checks and a preview; may be
 * published only with no blockers) | failed (could not be read at all) -> live (published; `live_period` = `period_month`)
 * -> voided (replaced by a newer upload of the same month, or withdrawn; facts kept, customer rows purged). A pending upload
 * nobody publishes ends `discarded`. Nothing is deleted.
 */
class ComUpload extends Model
{
    public const QUEUED = 'queued';

    public const PROCESSING = 'processing';

    public const PENDING = 'pending';

    public const FAILED = 'failed';

    public const LIVE = 'live';

    public const VOIDED = 'voided';

    public const DISCARDED = 'discarded';

    public const STATUS_LABELS = [
        self::QUEUED => 'Waiting to be read',
        self::PROCESSING => 'Being read',
        self::PENDING => 'Checked, not published',
        self::FAILED => 'Could not be read',
        self::LIVE => 'Live',
        self::VOIDED => 'Replaced',
        self::DISCARDED => 'Discarded',
    ];

    public const REPLACED_REASON = 'replaced';

    protected $table = 'com_uploads';

    protected $guarded = ['id'];

    protected $casts = [
        'period_month' => 'date',
        'live_period' => 'date',
        'checks' => 'array',
        'preview' => 'array',
        // The month's collection lacks Prev Month Payment and Offset Payment (read before they were kept, or missing in the file).
        'collection_partial' => 'boolean',
        'estimates_split' => 'boolean',
        'processed_at' => 'datetime',
        'published_at' => 'datetime',
        'voided_at' => 'datetime',
        'customers_purged_at' => 'datetime',
        'rows_read' => 'integer',
        'customer_count' => 'integer',
        'route_count' => 'integer',
        'district_count' => 'integer',
        'blocker_count' => 'integer',
        'warning_count' => 'integer',
        'file_size' => 'integer',
    ];

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    public function customerMonths(): HasMany
    {
        return $this->hasMany(ComCustomerMonth::class, 'upload_id');
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), self::LIVE);
    }

    public function isLive(): bool
    {
        return $this->status === self::LIVE;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function isWorking(): bool
    {
        return in_array($this->status, [self::QUEUED, self::PROCESSING], true);
    }

    public function canBePublished(): bool
    {
        return $this->status === self::PENDING && $this->blocker_count === 0 && $this->period_month !== null;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status);
    }
}
