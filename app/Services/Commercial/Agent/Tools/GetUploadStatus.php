<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\BillingUploadService;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;

/**
 * Which months of the region are uploaded (BillingUploadService::statusFor(), read only): live months, months missing
 * between the first and the latest, whether last calendar month is in, and months whose collection is partial. There is no
 * upload deadline in the module, so none is stated.
 */
class GetUploadStatus extends CommercialTool
{
    public function __construct(CommercialScope $scope, CommercialKpiService $kpi, protected BillingUploadService $uploads)
    {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_upload_status';
    }

    public function description(): string
    {
        return 'Which months of the region\'s Detailed Billing Report are uploaded and live: the latest month, months missing between the first and the latest upload, whether last calendar month is uploaded yet, and months whose collection is partial (read before Prev Month Payment and Offset Payment were kept). Use it to explain missing or weak figures.';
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
            'region' => true,
            'uploaded_months' => ['*' => true],
            'latest_month' => true,
            'missing_months' => ['*' => true],
            'last_calendar_month' => true,
            'last_calendar_month_uploaded' => true,
            'partial_collection_months' => ['*' => true],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $status = $this->uploads->statusFor($user, $arguments['region_id'] ?? null);
        $labels = fn (array $keys) => array_map(fn ($key) => self::monthLabel($key), $keys);

        return [
            'region' => $status['region_id'] ? $this->kpi->context($user, $status['region_id'])['region_name'] : null,
            'uploaded_months' => $labels(array_slice($status['live_months'], 0, 24)),
            'latest_month' => self::monthLabel($status['latest_month']),
            'missing_months' => $labels($status['missing_months']),
            'last_calendar_month' => self::monthLabel($status['last_calendar_month']),
            'last_calendar_month_uploaded' => $status['last_calendar_month_live'],
            'partial_collection_months' => $labels($status['partial_collection_months']),
        ];
    }
}
