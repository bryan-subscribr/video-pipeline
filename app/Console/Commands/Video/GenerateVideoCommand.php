<?php

namespace App\Console\Commands\Video;

use App\Jobs\Video\GenerateVoiceover;
use App\Jobs\Video\TranscribeVoiceover;
use App\Models\VideoProject;
use App\Services\FfmpegService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class GenerateVideoCommand extends Command
{
    protected $signature = 'video:generate
        {--name= : Project name}
        {--script-file= : Path to a text file containing the script}
        {--table-id= : Baserow table ID to use for clip chunks (required)}
        {--voice-id= : Override the default AI33 Pro voice ID}
        {--voiceover-file= : Path to an existing MP3 file — skips TTS generation}';

    protected $description = 'Start the video generation pipeline from a script';

    public function handle(FfmpegService $ffmpegService): int
    {
        $name = $this->option('name') ?? 'Untitled Video Project';
        $scriptFile = $this->option('script-file');
        $voiceoverFile = $this->option('voiceover-file');

        $tableId = $this->option('table-id');
        if (empty($tableId) || ! is_numeric($tableId)) {
            $this->error('--table-id is required. Duplicate the Baserow template table and pass its integer ID.');

            return self::FAILURE;
        }
        $tableId = (int) $tableId;

        if ($scriptFile !== null) {
            if (! file_exists($scriptFile)) {
                $this->error("Script file not found: {$scriptFile}");

                return self::FAILURE;
            }
            $scriptText = file_get_contents($scriptFile);
        } else {
            $this->info('No --script-file provided. Reading script from stdin...');
            $scriptText = file_get_contents('php://stdin');
        }

        if (empty(trim((string) $scriptText))) {
            $this->error('Script text is empty. Provide --script-file or pipe text via stdin.');

            return self::FAILURE;
        }

        $metadata = [];
        $voiceId = $this->option('voice-id');
        if ($voiceId !== null) {
            $metadata['voice_id'] = $voiceId;
        }

        $project = VideoProject::create([
            'name' => $name,
            'status' => VideoProject::STATUS_PENDING,
            'script_text' => $scriptText,
            'baserow_table_id' => $tableId,
            'metadata' => ! empty($metadata) ? $metadata : null,
            'started_at' => now(),
        ]);

        $this->info("Video project created: ID {$project->id}");
        $this->info("Name: {$project->name}");

        if ($voiceoverFile !== null) {
            if (! file_exists($voiceoverFile)) {
                $this->error("Voiceover file not found: {$voiceoverFile}");
                $project->markFailed('Voiceover file not found.');

                return self::FAILURE;
            }

            $this->info('Uploading voiceover to S3...');

            $s3Path = "video-projects/{$project->id}/voiceover.mp3";
            Storage::disk('s3')->put($s3Path, file_get_contents($voiceoverFile));
            $voiceoverUrl = Storage::disk('s3')->url($s3Path);

            $duration = $ffmpegService->getMediaDuration($voiceoverFile);

            $project->update([
                'voiceover_url' => $voiceoverUrl,
                'voiceover_duration_seconds' => $duration,
            ]);

            $this->info("Voiceover uploaded ({$duration}s). Queuing transcription...");

            TranscribeVoiceover::dispatch($project);

            $this->info('Status: pending → transcription queued (TTS skipped)');
        } else {
            GenerateVoiceover::dispatch($project);

            $this->info('Status: pending → voiceover generation queued');
        }

        $this->info("Monitor with: php artisan video:status {$project->id} --watch");

        return self::SUCCESS;
    }
}
