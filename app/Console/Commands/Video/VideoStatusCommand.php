<?php

namespace App\Console\Commands\Video;

use App\Models\VideoProject;
use App\Services\BaserowService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class VideoStatusCommand extends Command
{
    protected $signature = 'video:status
        {project_id : The video project ID}
        {--watch : Poll status every 5 seconds}';

    protected $description = 'Show the current status of a video generation project';

    /**
     * Rough expected duration (seconds) for each stage, used for estimates.
     * These are approximations — generating scales with clip count.
     */
    private const STAGE_ESTIMATES = [
        VideoProject::STATUS_VOICEOVER => 45,
        VideoProject::STATUS_TRANSCRIBING => 30,
        VideoProject::STATUS_CHUNKING => 10,
        VideoProject::STATUS_PROMPTING => 60,
        VideoProject::STATUS_GENERATING => null, // computed dynamically
        VideoProject::STATUS_DOWNLOADING => 120,
        VideoProject::STATUS_TRIMMING => 30,
        VideoProject::STATUS_STITCHING => 60,
        VideoProject::STATUS_CAPTIONING => 90,
    ];

    /** Timestamp of the last known status, used to track time-in-stage. */
    private ?string $lastKnownStatus = null;

    private ?Carbon $stageStartedAt = null;

    public function handle(BaserowService $baserowService): int
    {
        $projectId = $this->argument('project_id');
        $watch = $this->option('watch');

        do {
            $project = VideoProject::find($projectId);
            if (! $project) {
                $this->error("Video project {$projectId} not found.");

                return self::FAILURE;
            }

            // Track when the current stage started
            if ($project->status !== $this->lastKnownStatus) {
                $this->lastKnownStatus = $project->status;
                $this->stageStartedAt = now();
            }

            if ($watch) {
                $this->output->write("\033[2J\033[H");
            }

            $this->displayProjectStatus($project, $baserowService);

            if ($watch && ! in_array($project->status, [VideoProject::STATUS_COMPLETE, VideoProject::STATUS_FAILED])) {
                sleep(5);
            } else {
                break;
            }
        } while (true);

        return self::SUCCESS;
    }

    private function displayProjectStatus(VideoProject $project, BaserowService $baserowService): void
    {
        $now = now();

        $this->line('');
        $this->info("╔══ Video Project #{$project->id} ══════════════════════════════");
        $this->info("║  {$project->name}");
        $this->line('╚════════════════════════════════════════════════════════════');
        $this->line('');

        // Status line with stage label
        $stageLabel = $this->stageLabel($project->status);
        $this->info("  Status   : {$stageLabel}");

        // Elapsed time in current stage
        if ($this->stageStartedAt !== null && ! in_array($project->status, [VideoProject::STATUS_COMPLETE, VideoProject::STATUS_FAILED, VideoProject::STATUS_PENDING])) {
            $elapsedSec = (int) $this->stageStartedAt->diffInSeconds($now);
            $this->line('  In stage : '.$this->formatDuration($elapsedSec));

            // Estimate remaining
            $estimate = $this->estimateRemaining($project, $elapsedSec, $baserowService);
            if ($estimate !== null) {
                $this->line("  Est. left: {$estimate}");
            }
        }

        // Overall elapsed
        if ($project->started_at) {
            $totalElapsed = (int) $project->started_at->diffInSeconds($now);
            $this->line('  Total    : '.$this->formatDuration($totalElapsed).' since start');
        }

        $this->line('');

        // Stage-specific detail
        $this->displayStageDetail($project, $baserowService);

        // Auth issues — pipeline paused awaiting fresh cookies
        $authIssues = $project->metadata['veo_auth_issues'] ?? null;
        if ($authIssues && $project->status === VideoProject::STATUS_GENERATING) {
            $this->line('');
            $this->error('  ⚠  PIPELINE PAUSED — Stale VEO session cookies detected');
            $this->line('  The following accounts need a fresh __Secure-next-auth.session-token:');
            $this->line('');
            foreach ($authIssues['accounts'] ?? [] as $acct) {
                $this->warn("    • Account #{$acct['id']} ({$acct['label']}): {$acct['reason']}");
            }
            $this->line('');
            $this->line('  Steps to fix:');
            $this->line('    1. Open Chrome → labs.google/fx → log in to the affected account');
            $this->line('    2. DevTools → Application → Cookies → labs.google');
            $this->line('    3. Copy __Secure-next-auth.session-token value');
            $this->line('    4. Update the account in the DB or run: php artisan veo:update-cookie {id} {token}');
            $this->line('  The pipeline will resume automatically within 5 minutes once fixed.');
        }

        // Errors / completion
        if ($project->error_message) {
            $this->line('');
            $this->error("  ERROR: {$project->error_message}");
        }

        if ($project->final_video_url) {
            $this->line('');
            $this->info("  Final video: {$project->final_video_url}");
        }

        if ($project->completed_at) {
            $total = (int) $project->started_at?->diffInSeconds($project->completed_at);
            $this->line('  Completed in: '.$this->formatDuration($total));
        }

        $this->line('');
        $this->line('  Updated '.now()->format('H:i:s'));
    }

    private function displayStageDetail(VideoProject $project, BaserowService $baserowService): void
    {
        $status = $project->status;

        if ($project->voiceover_duration_seconds) {
            $dur = round($project->voiceover_duration_seconds, 1);
            $this->line("  Voiceover: {$dur}s");
        }

        if ($project->chunk_count) {
            $this->line("  Chunks   : {$project->chunk_count}");
        }

        // Generating: show per-status clip breakdown + progress bar
        if (in_array($status, [VideoProject::STATUS_GENERATING]) && ! empty($project->baserow_row_ids)) {
            $this->line('');
            $this->line('  ── Clip generation ──');
            $this->displayBaserowClipStatus($baserowService, $project->baserow_table_id, $project->baserow_row_ids);
        }

        // Downloading: show how many clips are in S3 already
        if ($status === VideoProject::STATUS_DOWNLOADING && $project->chunk_count) {
            $this->line('');
            $this->line("  Downloading {$project->chunk_count} clips from VEO → S3...");
        }

        if ($status === VideoProject::STATUS_STITCHING) {
            $this->line('');
            $this->line('  Stitching clips + overlaying voiceover...');
        }

        if ($status === VideoProject::STATUS_CAPTIONING) {
            $this->line('');
            $this->line('  Burning captions into final video...');
        }
    }

    /**
     * @param  array<int, int>  $rowIds
     */
    private function displayBaserowClipStatus(BaserowService $baserowService, ?int $tableId, array $rowIds): void
    {
        if ($tableId === null) {
            $this->warn('  Baserow table ID not set.');

            return;
        }

        $statusCounts = ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0, 'other' => 0];

        foreach ($rowIds as $rowId) {
            $row = $baserowService->getRow($tableId, $rowId);
            if ($row === false) {
                continue;
            }
            $rawStatus = $row['Status'] ?? 'unknown';
            $status = is_array($rawStatus) ? (string) ($rawStatus['value'] ?? 'unknown') : (string) $rawStatus;
            if (isset($statusCounts[$status])) {
                $statusCounts[$status]++;
            } else {
                $statusCounts['other']++;
            }
        }

        $total = count($rowIds);
        $completed = $statusCounts['completed'];
        $failed = $statusCounts['failed'];
        $processing = $statusCounts['processing'];
        $pending = $statusCounts['pending'];

        // Progress bar
        $barWidth = 30;
        $filled = $total > 0 ? (int) round($completed / $total * $barWidth) : 0;
        $bar = str_repeat('█', $filled).str_repeat('░', $barWidth - $filled);
        $pct = $total > 0 ? (int) round($completed / $total * 100) : 0;

        $this->line("  [{$bar}] {$pct}%  {$completed}/{$total}");
        $this->line('');
        $this->line("  ✓ completed : {$completed}");
        $this->line("  ⟳ processing: {$processing}");
        $this->line("  ○ pending   : {$pending}");
        if ($failed > 0) {
            $this->warn("  ✗ failed    : {$failed}");
        }
    }

    private function estimateRemaining(VideoProject $project, int $elapsedSec, BaserowService $baserowService): ?string
    {
        $status = $project->status;

        // Generating: estimate from clip completion rate
        if ($status === VideoProject::STATUS_GENERATING && ! empty($project->baserow_row_ids) && $project->baserow_table_id !== null) {
            $total = count($project->baserow_row_ids);
            if ($total === 0 || $elapsedSec < 10) {
                return 'calculating...';
            }

            // Count completed from metadata (fast — no Baserow calls)
            $metadata = $project->metadata ?? [];
            $completedIds = (array) ($metadata['veo_completed_row_ids'] ?? []);
            $completed = count($completedIds);

            if ($completed === 0) {
                // Estimate: ~90s per clip (VEO generation average)
                $estTotal = $total * 90;
                $remaining = max(0, $estTotal - $elapsedSec);

                return $this->formatDuration($remaining).' (est.)';
            }

            // Rate-based estimate
            $rate = $completed / $elapsedSec; // clips per second
            $remaining = $total - $completed;
            $estSeconds = $rate > 0 ? (int) ($remaining / $rate) : null;

            if ($estSeconds === null) {
                return null;
            }

            return $this->formatDuration($estSeconds)." ({$completed}/{$total} clips done)";
        }

        // Fixed-estimate stages
        $expected = self::STAGE_ESTIMATES[$status] ?? null;

        // Scale voiceover estimate by script word count
        if ($status === VideoProject::STATUS_VOICEOVER && ! empty($project->script_text)) {
            $words = str_word_count((string) $project->script_text);
            $expected = max(20, (int) ($words / 3)); // ~3 words/sec TTS
        }

        // Scale prompting estimate by chunk count
        if ($status === VideoProject::STATUS_PROMPTING && $project->chunk_count) {
            $expected = max(30, $project->chunk_count * 4);
        }

        if ($expected === null) {
            return null;
        }

        $remaining = max(0, $expected - $elapsedSec);

        if ($remaining === 0) {
            return 'any moment now';
        }

        return $this->formatDuration($remaining).' (est.)';
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return "{$seconds}s";
        }

        $mins = (int) ($seconds / 60);
        $secs = $seconds % 60;

        if ($mins < 60) {
            return $secs > 0 ? "{$mins}m {$secs}s" : "{$mins}m";
        }

        $hours = (int) ($mins / 60);
        $mins = $mins % 60;

        return $mins > 0 ? "{$hours}h {$mins}m" : "{$hours}h";
    }

    private function stageLabel(string $status): string
    {
        return match ($status) {
            VideoProject::STATUS_PENDING => '⏳ pending',
            VideoProject::STATUS_VOICEOVER => '🎙  generating voiceover (ElevenLabs TTS)',
            VideoProject::STATUS_TRANSCRIBING => '📝 transcribing voiceover (Whisper)',
            VideoProject::STATUS_CHUNKING => '✂️  splitting into clip chunks',
            VideoProject::STATUS_PROMPTING => '🤖 generating VEO prompts (Claude AI)',
            VideoProject::STATUS_GENERATING => '🎬 generating VEO clips',
            VideoProject::STATUS_DOWNLOADING => '⬇️  downloading & trimming clips',
            VideoProject::STATUS_TRIMMING => '✂️  trimming clips',
            VideoProject::STATUS_STITCHING => '🎞  stitching final video',
            VideoProject::STATUS_CAPTIONING => '💬 burning captions',
            VideoProject::STATUS_COMPLETE => '✅ complete',
            VideoProject::STATUS_FAILED => '❌ failed',
            default => $status,
        };
    }
}
