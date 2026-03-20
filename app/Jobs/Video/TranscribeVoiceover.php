<?php

namespace App\Jobs\Video;

use App\Models\VideoProject;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TranscribeVoiceover implements ShouldQueue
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

    public function handle(): void
    {
        Log::info('Transcribing voiceover for word-level timing.', [
            'event' => 'VIDEO_TRANSCRIBE_STARTED',
            'video_project_id' => $this->videoProject->id,
        ]);

        $this->videoProject->transitionTo(VideoProject::STATUS_TRANSCRIBING);

        // Download voiceover from S3 to temp file
        $s3Path = "video-projects/{$this->videoProject->id}/voiceover.mp3";
        $audioContent = Storage::disk('s3')->get($s3Path);
        if ($audioContent === null) {
            throw new \RuntimeException('Could not download voiceover from S3.');
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'whisper_');
        $tempFileMp3 = $tempFile.'.mp3';
        try {
            file_put_contents($tempFileMp3, $audioContent);

            // Call OpenAI Whisper API for word-level timestamps
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.config('services.openai.api_key'),
            ])
                ->timeout(120)
                ->attach('file', file_get_contents($tempFileMp3), 'voiceover.mp3')
                ->post('https://api.openai.com/v1/audio/transcriptions', [
                    'model' => 'whisper-1',
                    'response_format' => 'verbose_json',
                    'timestamp_granularities' => ['word', 'segment'],
                ]);

            if (! $response->successful()) {
                throw new \RuntimeException('Whisper API request failed: '.$response->body());
            }

            $transcriptData = $response->json();

            $this->videoProject->update([
                'transcript_data' => $transcriptData,
            ]);

            Log::info('Voiceover transcription completed.', [
                'event' => 'VIDEO_TRANSCRIBE_COMPLETED',
                'video_project_id' => $this->videoProject->id,
                'word_count' => count($transcriptData['words'] ?? []),
                'segment_count' => count($transcriptData['segments'] ?? []),
            ]);

            CreateClipChunks::dispatch($this->videoProject);
        } finally {
            @unlink($tempFile);
            @unlink($tempFileMp3);
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('Voiceover transcription permanently failed.', [
            'event' => 'VIDEO_TRANSCRIBE_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('Transcription failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:transcribe',
        ];
    }
}
