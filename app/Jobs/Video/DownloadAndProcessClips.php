<?php

namespace App\Jobs\Video;

use App\Models\VeoAccount;
use App\Models\VideoProject;
use App\Services\BaserowService;
use App\Services\FfmpegService;
use App\Services\Video\VeoAccountPoolService;
use App\Services\Video\VeoApiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class DownloadAndProcessClips implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $timeout = 900;

    public $backoff = [120, 300];

    /** Sentinel used in veo_account_assignments for single-account (config-based) mode. */
    private const SINGLE_ACCOUNT_ID = 0;

    public function __construct(
        protected VideoProject $videoProject
    ) {
        $this->onQueue('video-pipeline');
    }

    public function handle(
        BaserowService $baserowService,
        FfmpegService $ffmpegService,
        VeoApiService $veoApi,
        VeoAccountPoolService $pool,
    ): void {
        Log::info('Downloading and processing VEO clips.', [
            'event' => 'VIDEO_DOWNLOAD_STARTED',
            'video_project_id' => $this->videoProject->id,
        ]);

        $this->videoProject->transitionTo(VideoProject::STATUS_DOWNLOADING);

        $tableId = $this->videoProject->baserow_table_id;
        if ($tableId === null) {
            throw new \RuntimeException('No Baserow table ID set on this video project. Pass --table-id when generating.');
        }

        $rowIds = $this->videoProject->baserow_row_ids ?? [];
        $totalDuration = $this->videoProject->voiceover_duration_seconds ?? 0.0;

        [$sessionCookiesByRowId, $bearerTokensByRowId] = $this->buildAccountCredentialMaps($pool);

        $rows = $this->fetchAllRows($baserowService, $tableId, $rowIds);

        $tempDir = sys_get_temp_dir().'/video_project_'.$this->videoProject->id;
        @mkdir($tempDir, 0755, true);

        $skippedCount = 0;

        try {
            foreach ($rows as $index => $row) {
                $sequence = (int) ($row['Sequence Number'] ?? ($index + 1));
                $rawVideoUrl = (string) ($row['Video_URL'] ?? '');
                $rowId = (int) $row['id'];

                // Skip clips with no URL — permanently failed during VEO generation.
                if ($rawVideoUrl === '') {
                    Log::warning('Skipping clip with no video URL.', [
                        'event' => 'VIDEO_CLIP_SKIPPED_NO_URL',
                        'video_project_id' => $this->videoProject->id,
                        'row_id' => $rowId,
                        'sequence' => $sequence,
                    ]);
                    $skippedCount++;

                    continue;
                }

                // Use first URL if VEO returned comma-separated multi-output.
                $videoUrl = trim(explode(',', $rawVideoUrl)[0]);

                $sessionCookie = $sessionCookiesByRowId[$rowId] ?? null;
                $bearerToken = $bearerTokensByRowId[$rowId] ?? null;

                // Resolve media: placeholder URLs written when download URL was unavailable.
                if (str_starts_with($videoUrl, 'media:')) {
                    $mediaName = substr($videoUrl, 6);
                    try {
                        $videoUrl = $veoApi->getVideoDownloadUrl($mediaName, $sessionCookie, $bearerToken);
                    } catch (\RuntimeException $e) {
                        Log::warning('Could not resolve media: URL — skipping clip.', [
                            'event' => 'VIDEO_CLIP_SKIPPED_UNRESOLVABLE',
                            'video_project_id' => $this->videoProject->id,
                            'row_id' => $rowId,
                            'sequence' => $sequence,
                            'media_name' => $mediaName,
                            'error' => $e->getMessage(),
                        ]);
                        $skippedCount++;

                        continue;
                    }
                }

                $rawPath = "{$tempDir}/chunk_{$sequence}_raw.mp4";

                // aisandbox: references are fetched directly from the VEO media API.
                if (str_starts_with($videoUrl, 'aisandbox:')) {
                    $mediaName = substr($videoUrl, 10);
                    try {
                        $bytes = $veoApi->downloadVideoBytes($mediaName, $bearerToken ?? $veoApi->getAccessToken());
                        file_put_contents($rawPath, $bytes);
                    } catch (\Exception $e) {
                        Log::warning('aisandbox: media fetch failed — skipping clip.', [
                            'event' => 'VIDEO_CLIP_SKIPPED_AISANDBOX_FAILED',
                            'video_project_id' => $this->videoProject->id,
                            'row_id' => $rowId,
                            'sequence' => $sequence,
                            'media_name' => $mediaName,
                            'error' => $e->getMessage(),
                        ]);
                        $skippedCount++;

                        continue;
                    }

                    goto clip_downloaded;
                }

                $mediaId = (string) ($row['Media ID'] ?? '');

                try {
                    $this->downloadFile($videoUrl, $rawPath);
                } catch (\Exception $e) {
                    // Signed GCS URLs expire after a few hours. Re-resolve via Media ID and retry once.
                    if ($mediaId !== '' && $this->isExpiredUrlError($e->getMessage())) {
                        Log::warning('Download URL expired — re-resolving via Media ID.', [
                            'event' => 'VIDEO_CLIP_URL_EXPIRED_RETRY',
                            'video_project_id' => $this->videoProject->id,
                            'sequence' => $sequence,
                            'media_id' => $mediaId,
                        ]);

                        try {
                            $videoUrl = $veoApi->getVideoDownloadUrl($mediaId, $sessionCookie, $bearerToken);
                            $this->downloadFile($videoUrl, $rawPath);
                        } catch (\Exception $e2) {
                            Log::warning('Re-resolved URL also failed — skipping clip.', [
                                'event' => 'VIDEO_CLIP_SKIPPED_DOWNLOAD_FAILED',
                                'video_project_id' => $this->videoProject->id,
                                'sequence' => $sequence,
                                'error' => $e2->getMessage(),
                            ]);
                            $skippedCount++;

                            continue;
                        }
                    } else {
                        Log::warning('Clip download failed and cannot be re-resolved — skipping.', [
                            'event' => 'VIDEO_CLIP_SKIPPED_DOWNLOAD_FAILED',
                            'video_project_id' => $this->videoProject->id,
                            'sequence' => $sequence,
                            'error' => $e->getMessage(),
                        ]);
                        $skippedCount++;

                        continue;
                    }
                }

                clip_downloaded:
                $startSec = (float) ($row['Start Time'] ?? 0);
                $nextStartSec = isset($rows[$index + 1])
                    ? (float) ($rows[$index + 1]['Start Time'] ?? 0)
                    : $totalDuration;
                $targetDuration = max(1.0, $nextStartSec - $startSec);

                $trimmedPath = "{$tempDir}/chunk_{$sequence}_trimmed.mp4";
                $rawDuration = $ffmpegService->getMediaDuration($rawPath);

                if ($rawDuration > $targetDuration + 0.1) {
                    $ffmpegService->trimClip($rawPath, 0, $targetDuration, $trimmedPath);
                } else {
                    copy($rawPath, $trimmedPath);
                }

                $s3Path = "video-projects/{$this->videoProject->id}/clips/chunk_{$sequence}_trimmed.mp4";
                Storage::disk('s3')->put($s3Path, file_get_contents($trimmedPath));
                $trimmedUrl = Storage::disk('s3')->url($s3Path);

                $baserowService->updateRow($tableId, $rowId, [
                    'Video_URL' => $trimmedUrl,
                    'Completed At' => now()->toIso8601String(),
                ]);

                Log::info('Clip downloaded, trimmed, and uploaded.', [
                    'event' => 'VIDEO_CLIP_PROCESSED',
                    'video_project_id' => $this->videoProject->id,
                    'sequence' => $sequence,
                    'raw_duration' => $rawDuration,
                    'target_duration' => $targetDuration,
                ]);
            }

            $processedCount = count($rows) - $skippedCount;

            if ($processedCount === 0) {
                throw new \RuntimeException('All clips failed to download — cannot stitch video.');
            }

            $this->videoProject->transitionTo(VideoProject::STATUS_TRIMMING);

            Log::info('All clips downloaded and processed.', [
                'event' => 'VIDEO_DOWNLOAD_COMPLETED',
                'video_project_id' => $this->videoProject->id,
                'processed_count' => $processedCount,
                'skipped_count' => $skippedCount,
            ]);

            StitchFinalVideo::dispatch($this->videoProject);
        } finally {
            $this->cleanupTempDir($tempDir);
        }
    }

    /**
     * Build maps of rowId → session cookie and rowId → bearer token.
     *
     * @return array{array<int, string|null>, array<int, string|null>}
     */
    private function buildAccountCredentialMaps(VeoAccountPoolService $pool): array
    {
        $this->videoProject->refresh();
        $assignments = (array) ($this->videoProject->metadata['veo_account_assignments'] ?? []);

        if (empty($assignments)) {
            return [[], []];
        }

        $accountIds = array_unique(array_values($assignments));
        $accountIds = array_filter($accountIds, fn ($id) => (int) $id !== self::SINGLE_ACCOUNT_ID);

        $accounts = VeoAccount::whereIn('id', $accountIds)->get()->keyBy('id');

        foreach ($accounts as $account) {
            try {
                $pool->getAccessToken($account);
                $account->refresh();
            } catch (\RuntimeException) {
                // Leave bearer_token as-is; fall back to main account.
            }
        }

        $cookies = [];
        $bearers = [];
        foreach ($assignments as $rowId => $accountId) {
            if ((int) $accountId === self::SINGLE_ACCOUNT_ID) {
                $cookies[(int) $rowId] = null;
                $bearers[(int) $rowId] = null;
            } else {
                $account = $accounts->get((int) $accountId);
                $cookies[(int) $rowId] = $account?->session_token;
                $bearers[(int) $rowId] = $account?->bearer_token;
            }
        }

        return [$cookies, $bearers];
    }

    /**
     * @param  array<int, int>  $rowIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchAllRows(BaserowService $baserowService, int $tableId, array $rowIds): array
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

    /**
     * Download a file from a URL to a local path.
     * Handles labs.google authenticated URLs via session cookie redirect.
     */
    private function downloadFile(string $url, string $localPath): void
    {
        $downloadUrl = $this->resolveDownloadUrl($url);

        $response = Http::timeout(120)->get($downloadUrl);
        if (! $response->successful()) {
            throw new \RuntimeException("Failed to download file from {$downloadUrl}: HTTP {$response->status()}");
        }

        file_put_contents($localPath, $response->body());
    }

    private function isExpiredUrlError(string $message): bool
    {
        return str_contains($message, 'HTTP 401')
            || str_contains($message, 'HTTP 403')
            || str_contains($message, 'HTTP 410');
    }

    /**
     * Resolve a labs.google redirect URL to a direct downloadable GCS URL.
     */
    private function resolveDownloadUrl(string $url): string
    {
        if (! str_contains($url, 'labs.google')) {
            return $url;
        }

        $sessionToken = config('services.google_labs.session_token');
        if (empty($sessionToken)) {
            throw new \RuntimeException('GOOGLE_LABS_SESSION_TOKEN is not configured but a labs.google URL was encountered.');
        }

        $response = Http::withHeaders([
            'Cookie' => "__Secure-next-auth.session-token={$sessionToken}",
        ])
            ->timeout(30)
            ->withoutRedirecting()
            ->get($url);

        $location = $response->header('Location');
        if (empty($location)) {
            throw new \RuntimeException("labs.google URL did not redirect to a downloadable URL. HTTP {$response->status()}");
        }

        Log::info('Resolved labs.google URL to GCS.', [
            'event' => 'VIDEO_CLIP_URL_RESOLVED',
            'video_project_id' => $this->videoProject->id,
        ]);

        return $location;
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
        Log::error('Clip download and processing permanently failed.', [
            'event' => 'VIDEO_DOWNLOAD_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('Download/trim failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:download',
        ];
    }
}
