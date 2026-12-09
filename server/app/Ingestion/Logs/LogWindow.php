<?php

namespace App\Ingestion\Logs;

/**
 * Result of a paginated log fetch (one stream, one run).
 */
final class LogWindow
{
    /**
     * @param  list<array<string,mixed>>  $rows  newest first, with "occurrence" set
     * @param  list<string>  $anomalies
     */
    public function __construct(
        public readonly array $rows,
        public readonly int $pages,
        public readonly int $rowsFetched,
        public readonly bool $reachedWatermark,
        public readonly bool $reachedEnd,
        public readonly array $anomalies,
        public readonly ?string $newestLocal,
        public readonly ?string $oldestLocal,
        public readonly ?string $error = null,
        public readonly ?string $errorClass = null,
    ) {}

    public function failed(): bool
    {
        return $this->error !== null;
    }

    /**
     * Whether logs between the watermark and the oldest fetched row may be missing.
     */
    public function hasGap(?string $watermark): bool
    {
        return $watermark !== null && ! $this->failed() && ! $this->reachedWatermark
            && $this->oldestLocal !== null && $this->oldestLocal > $watermark;
    }
}
