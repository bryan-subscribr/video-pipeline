<?php

namespace App\Console\Commands\Video;

use App\Jobs\Video\AddCaptionsToVideo;
use App\Jobs\Video\CreateClipChunks;
use App\Jobs\Video\DownloadAndProcessClips;
use App\Jobs\Video\GenerateVeoClips;
use App\Jobs\Video\GenerateVeoPrompts;
use App\Jobs\Video\GenerateVoiceover;
use App\Jobs\Video\PollVeoCompletion;
use App\Jobs\Video\StitchFinalVideo;
use App\Jobs\Video\TranscribeVoiceover;
use App\Models\VideoProject;
use Illuminate\Console\Command;

class RetryVideoStepCommand extends Command
{
    protected $signature = 'video:retry
        {project_id : The video project ID}
        {--step= : The pipeline step to retry (voiceover, transcribe, chunk, prompt, generate, poll, download, stitch, captions)}';

    protected $description = 'Retry a specific step of a failed video generation pipeline';

    /** @var array<string, class-string> */
    private array $stepJobMap = [
        'voiceover' => GenerateVoiceover::class,
        'transcribe' => TranscribeVoiceover::class,
        'chunk' => CreateClipChunks::class,
        'prompt' => GenerateVeoPrompts::class,
        'generate' => GenerateVeoClips::class,
        'poll' => PollVeoCompletion::class,
        'download' => DownloadAndProcessClips::class,
        'stitch' => StitchFinalVideo::class,
        'captions' => AddCaptionsToVideo::class,
    ];

    public function handle(): int
    {
        $projectId = $this->argument('project_id');
        $step = $this->option('step');

        $project = VideoProject::find($projectId);
        if (! $project) {
            $this->error("Video project {$projectId} not found.");

            return self::FAILURE;
        }

        if ($step === null) {
            $step = $this->inferStepFromStatus($project->status);
            if ($step === null) {
                $this->error("Cannot infer step from status '{$project->status}'. Use --step to specify.");
                $this->line('Available steps: '.implode(', ', array_keys($this->stepJobMap)));

                return self::FAILURE;
            }
            $this->info("Inferred step from status: {$step}");
        }

        if (! isset($this->stepJobMap[$step])) {
            $this->error("Unknown step: {$step}");
            $this->line('Available steps: '.implode(', ', array_keys($this->stepJobMap)));

            return self::FAILURE;
        }

        // Clear error and reset status to the appropriate state for this step
        $stepStatusMap = [
            'voiceover' => VideoProject::STATUS_VOICEOVER,
            'transcribe' => VideoProject::STATUS_TRANSCRIBING,
            'chunk' => VideoProject::STATUS_CHUNKING,
            'prompt' => VideoProject::STATUS_PROMPTING,
            'generate' => VideoProject::STATUS_GENERATING,
            'poll' => VideoProject::STATUS_GENERATING,
            'download' => VideoProject::STATUS_DOWNLOADING,
            'stitch' => VideoProject::STATUS_STITCHING,
            'captions' => VideoProject::STATUS_CAPTIONING,
        ];

        $project->update([
            'error_message' => null,
            'status' => $stepStatusMap[$step] ?? $project->status,
        ]);

        $jobClass = $this->stepJobMap[$step];
        $jobClass::dispatch($project);

        $this->info("Dispatched {$step} step for project #{$project->id}");
        $this->info("Monitor with: php artisan video:status {$project->id} --watch");

        return self::SUCCESS;
    }

    private function inferStepFromStatus(string $status): ?string
    {
        return match ($status) {
            VideoProject::STATUS_PENDING, VideoProject::STATUS_VOICEOVER => 'voiceover',
            VideoProject::STATUS_TRANSCRIBING => 'transcribe',
            VideoProject::STATUS_CHUNKING => 'chunk',
            VideoProject::STATUS_PROMPTING => 'prompt',
            VideoProject::STATUS_GENERATING => 'generate',
            VideoProject::STATUS_DOWNLOADING => 'download',
            VideoProject::STATUS_TRIMMING, VideoProject::STATUS_STITCHING => 'stitch',
            VideoProject::STATUS_CAPTIONING => 'captions',
            VideoProject::STATUS_FAILED => null, // Can't infer from failed
            default => null,
        };
    }
}
