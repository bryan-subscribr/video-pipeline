<?php

namespace App\Jobs\Video;

use App\Models\VideoProject;
use App\Services\BaserowService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PollVeoCompletion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 180; // 180 * 60s delay = 3 hours max polling

    public $timeout = 120;

    public function __construct(
        protected VideoProject $videoProject
    ) {
        $this->onQueue('video-pipeline');
    }

    public function handle(BaserowService $baserowService): void
    {
        $tableId = $this->videoProject->baserow_table_id;
        if ($tableId === null) {
            throw new \RuntimeException('No Baserow table ID set on this video project. Pass --table-id when generating.');
        }

        $rowIds = $this->videoProject->baserow_row_ids ?? [];
        if (empty($rowIds)) {
            throw new \RuntimeException('No Baserow row IDs found on project.');
        }

        // VEO extension uses lowercase statuses: pending, processing, completed, failed
        $statusCounts = [
            'pending' => 0,
            'processing' => 0,
            'completed' => 0,
            'failed' => 0,
            'other' => 0,
        ];

        $failedRows = [];

        foreach ($rowIds as $rowId) {
            $row = $baserowService->getRow($tableId, $rowId);
            if ($row === false) {
                $statusCounts['other']++;

                continue;
            }

            $status = is_array($row['Status'] ?? null)
                ? (string) ($row['Status']['value'] ?? 'unknown')
                : (string) ($row['Status'] ?? 'unknown');

            if (isset($statusCounts[$status])) {
                $statusCounts[$status]++;
            } else {
                $statusCounts['other']++;
            }

            if ($status === 'failed') {
                $retryCount = (int) ($row['Retry Count'] ?? 0);
                $failedRows[] = ['id' => $rowId, 'retry_count' => $retryCount];
            }
        }

        $total = count($rowIds);
        $readyCount = $statusCounts['completed'];

        Log::info('Polling VEO completion status.', [
            'event' => 'VIDEO_VEO_POLL',
            'video_project_id' => $this->videoProject->id,
            'attempt' => $this->attempts(),
            'total' => $total,
            'status_counts' => $statusCounts,
        ]);

        // All clips ready — move to download phase
        if ($readyCount === $total) {
            // Re-fetch to prevent duplicate dispatches from stale queue attempts
            $this->videoProject->refresh();
            if ($this->videoProject->status !== VideoProject::STATUS_GENERATING) {
                return;
            }

            Log::info('All VEO clips are ready.', [
                'event' => 'VIDEO_VEO_ALL_READY',
                'video_project_id' => $this->videoProject->id,
            ]);

            $this->videoProject->transitionTo(VideoProject::STATUS_DOWNLOADING);
            DownloadAndProcessClips::dispatch($this->videoProject);

            return;
        }

        // Handle failed rows — retry up to 5 times by resetting to 'pending'
        foreach ($failedRows as $failedRow) {
            if ($failedRow['retry_count'] < 5) {
                $baserowService->updateRow($tableId, $failedRow['id'], [
                    'Status' => 'pending',
                    'Retry Count' => $failedRow['retry_count'] + 1,
                ]);
            }
        }

        // Check for permanent failures (all failed rows exhausted retries)
        $permanentFailures = count(array_filter($failedRows, fn ($r) => $r['retry_count'] >= 5));
        if ($permanentFailures > 0 && ($readyCount + $permanentFailures) === $total) {
            Log::error('VEO generation has permanently failed rows.', [
                'event' => 'VIDEO_VEO_PERMANENT_FAILURES',
                'video_project_id' => $this->videoProject->id,
                'permanent_failures' => $permanentFailures,
            ]);

            $this->videoProject->markFailed("{$permanentFailures} clips permanently failed VEO generation.");

            return;
        }

        // Still generating — release back to queue with 60s delay
        $this->release(60);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('VEO polling permanently failed.', [
            'event' => 'VIDEO_VEO_POLL_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('VEO polling failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:polling',
        ];
    }
}
