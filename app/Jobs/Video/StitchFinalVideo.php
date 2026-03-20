<?php

namespace App\Jobs\Video;

use App\Models\VideoProject;
use App\Services\BaserowService;
use App\Services\FfmpegService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class StitchFinalVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $timeout = 1200;

    public $backoff = [120, 600];

    public function __construct(
        protected VideoProject $videoProject
    ) {
        $this->onQueue('video-pipeline');
    }

    public function handle(BaserowService $baserowService, FfmpegService $ffmpegService): void
    {
        Log::info('Stitching final video.', [
            'event' => 'VIDEO_STITCH_STARTED',
            'video_project_id' => $this->videoProject->id,
        ]);

        $this->videoProject->transitionTo(VideoProject::STATUS_STITCHING);

        $tableId = $this->videoProject->baserow_table_id;
        if ($tableId === null) {
            throw new \RuntimeException('No Baserow table ID set on this video project. Pass --table-id when generating.');
        }

        $rowIds = $this->videoProject->baserow_row_ids ?? [];

        $tempDir = sys_get_temp_dir().'/video_stitch_'.$this->videoProject->id;
        @mkdir($tempDir, 0755, true);

        try {
            $rows = $this->fetchSortedRows($baserowService, $tableId, $rowIds);

            $clipPaths = [];
            $skippedCount = 0;
            foreach ($rows as $index => $row) {
                $sequence = (int) ($row['Sequence Number'] ?? ($index + 1));
                $rawVideoUrl = (string) ($row['Video_URL'] ?? '');

                // Skip clips that could not be processed or still have unresolved references.
                if ($rawVideoUrl === '' || str_starts_with($rawVideoUrl, 'aisandbox:')) {
                    Log::warning('Skipping clip with unprocessed URL during stitching.', [
                        'event' => 'VIDEO_STITCH_CLIP_SKIPPED',
                        'video_project_id' => $this->videoProject->id,
                        'row_id' => $row['id'],
                        'sequence' => $sequence,
                        'raw_url' => $rawVideoUrl,
                    ]);
                    $skippedCount++;

                    continue;
                }

                $videoUrl = trim(explode(',', $rawVideoUrl)[0]);

                $clipPath = "{$tempDir}/chunk_{$sequence}.mp4";
                $this->downloadFile($videoUrl, $clipPath);
                $clipPaths[] = $clipPath;
            }

            if (empty($clipPaths)) {
                throw new \RuntimeException('No clips available for stitching — all clips failed to process.');
            }

            if ($skippedCount > 0) {
                Log::warning('Some clips were skipped during stitching.', [
                    'event' => 'VIDEO_STITCH_PARTIAL',
                    'video_project_id' => $this->videoProject->id,
                    'skipped_count' => $skippedCount,
                    'total_count' => count($rows),
                ]);
            }

            // Download voiceover
            $voiceoverS3Path = "video-projects/{$this->videoProject->id}/voiceover.mp3";
            $voiceoverContent = Storage::disk('s3')->get($voiceoverS3Path);
            if ($voiceoverContent === null) {
                throw new \RuntimeException('Could not download voiceover from S3 for stitching.');
            }
            $voiceoverPath = "{$tempDir}/voiceover.mp3";
            file_put_contents($voiceoverPath, $voiceoverContent);

            // Stitch all clips
            $stitchedPath = "{$tempDir}/stitched.mp4";
            $ffmpegService->stitchClips($clipPaths, $stitchedPath);

            // Overlay voiceover
            $finalPath = "{$tempDir}/final.mp4";
            $ffmpegService->overlayAudio($stitchedPath, $voiceoverPath, $finalPath);

            // Upload final MP4 to S3
            $s3Path = "video-projects/{$this->videoProject->id}/final.mp4";
            Storage::disk('s3')->put($s3Path, file_get_contents($finalPath));
            $finalUrl = Storage::disk('s3')->url($s3Path);

            $this->videoProject->update([
                'final_video_url' => $finalUrl,
                'status' => VideoProject::STATUS_COMPLETE,
                'completed_at' => now(),
            ]);

            Log::info('Final video stitched and uploaded.', [
                'event' => 'VIDEO_STITCH_COMPLETED',
                'video_project_id' => $this->videoProject->id,
                'final_video_url' => $finalUrl,
                'clip_count' => count($clipPaths),
                'skipped_count' => $skippedCount,
            ]);
        } finally {
            $this->cleanupTempDir($tempDir);
        }
    }

    /**
     * @param  array<int, int>  $rowIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchSortedRows(BaserowService $baserowService, int $tableId, array $rowIds): array
    {
        $rows = [];
        foreach ($rowIds as $rowId) {
            $row = $baserowService->getRow($tableId, $rowId);
            if ($row !== false) {
                $rows[] = $row;
            }
        }

        usort($rows, fn (array $a, array $b) => ((int) ($a['Sequence Number'] ?? 0)) <=> ((int) ($b['Sequence Number'] ?? 0)));

        return $rows;
    }

    private function downloadFile(string $url, string $localPath): void
    {
        $response = Http::timeout(60)->get($url);
        if (! $response->successful()) {
            throw new \RuntimeException("Failed to download file from {$url}: HTTP {$response->status()}");
        }

        file_put_contents($localPath, $response->body());
    }

    private function cleanupTempDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $files = glob($dir.'/*');
        if (is_array($files)) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('Final video stitching permanently failed.', [
            'event' => 'VIDEO_STITCH_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('Stitching failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:stitch',
        ];
    }
}
