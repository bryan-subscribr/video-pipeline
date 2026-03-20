<?php

namespace App\Jobs\Video;

use App\Models\VideoProject;
use App\Services\Ai33ProService;
use App\Services\FfmpegService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class GenerateVoiceover implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $timeout = 300;

    public $backoff = [60, 300];

    public function __construct(
        protected VideoProject $videoProject
    ) {
        $this->onQueue('video-pipeline');
    }

    public function handle(Ai33ProService $ai33ProService, FfmpegService $ffmpegService): void
    {
        Log::info('Generating voiceover for video project.', [
            'event' => 'VIDEO_VOICEOVER_STARTED',
            'video_project_id' => $this->videoProject->id,
            'script_length' => strlen($this->videoProject->script_text),
        ]);

        $this->videoProject->transitionTo(VideoProject::STATUS_VOICEOVER);

        $voiceId = data_get($this->videoProject->metadata, 'voice_id');
        $audioBytes = $ai33ProService->generateSpeech(
            $this->videoProject->script_text,
            is_string($voiceId) ? $voiceId : null
        );

        if ($audioBytes === false) {
            throw new \RuntimeException('AI33 Pro TTS generation returned no audio.');
        }

        // Store voiceover to S3
        $s3Path = "video-projects/{$this->videoProject->id}/voiceover.mp3";
        Storage::disk('s3')->put($s3Path, $audioBytes);
        $voiceoverUrl = Storage::disk('s3')->url($s3Path);

        // Measure duration via ffprobe using a temp file
        $tempFile = tempnam(sys_get_temp_dir(), 'vo_');
        try {
            file_put_contents($tempFile, $audioBytes);
            $duration = $ffmpegService->getMediaDuration($tempFile);
        } finally {
            @unlink($tempFile);
        }

        $this->videoProject->update([
            'voiceover_url' => $voiceoverUrl,
            'voiceover_duration_seconds' => $duration,
        ]);

        Log::info('Voiceover generated successfully.', [
            'event' => 'VIDEO_VOICEOVER_COMPLETED',
            'video_project_id' => $this->videoProject->id,
            'duration_seconds' => $duration,
        ]);

        TranscribeVoiceover::dispatch($this->videoProject);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('Voiceover generation permanently failed.', [
            'event' => 'VIDEO_VOICEOVER_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('Voiceover generation failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:voiceover',
        ];
    }
}
