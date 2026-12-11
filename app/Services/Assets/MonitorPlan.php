<?php

namespace App\Services\Assets;

/** What MonitorLinkService decided before a row was written, to be carried out after it. */
final class MonitorPlan
{
    public function __construct(
        /** The computer the saved asset is connected to before the save. */
        public readonly ?int $fromHostId,
        /** The computer it is to be connected to after it. */
        public readonly ?int $toHostId,
        /** A MonitorLinkService::REASON_* code for why $fromHostId is being dropped. */
        public readonly ?string $releaseReason = null,
    ) {}

    public function changesLink(): bool
    {
        return $this->fromHostId !== $this->toHostId;
    }
}
