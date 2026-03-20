<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Ai33ProService
{
    private const POLL_INTERVAL_SECONDS = 5;

    private const POLL_MAX_ATTEMPTS = 120; // 10 minutes max

    private ?string $apiKey;

    private string $baseUrl;

    private ?string $defaultVoiceId;

    private string $modelId;

    private int $timeout;

    public function __construct()
    {
        $this->apiKey = config('services.ai33pro.api_key');
        $this->baseUrl = rtrim((string) config('services.ai33pro.base_url', 'https://api.ai33.pro/v1'), '/');
        $this->defaultVoiceId = config('services.ai33pro.voice_id');
        $this->modelId = (string) config('services.ai33pro.model_id', 'eleven_multilingual_v2');
        $this->timeout = (int) config('services.ai33pro.timeout', 120);
    }

    /**
     * Generate speech audio from text using the AI33 Pro async TTS API.
     * Submits the job, polls until complete, then downloads and returns raw MP3 bytes.
     *
     * @param  array<string, mixed>  $options  Additional TTS options (stability, similarity_boost, etc.)
     * @return string|false Raw MP3 audio bytes, or false on failure
     */
    public function generateSpeech(string $text, ?string $voiceId = null, array $options = []): string|false
    {
        if (! $this->isEnabled()) {
            Log::info('AI33 Pro API disabled, skipping TTS request.', [
                'event' => 'AI33PRO_API_DISABLED',
            ]);

            return false;
        }

        $voiceId = $voiceId ?? $this->defaultVoiceId;
        if (empty($voiceId)) {
            Log::error('AI33 Pro TTS request failed: no voice ID configured.', [
                'event' => 'AI33PRO_NO_VOICE_ID',
            ]);

            return false;
        }

        $taskId = $this->submitTtsTask($text, $voiceId, $options);
        if ($taskId === false) {
            return false;
        }

        $audioUrl = $this->pollForCompletion($taskId, $voiceId);
        if ($audioUrl === false) {
            return false;
        }

        return $this->downloadAudio($audioUrl, $voiceId);
    }

    /**
     * Submit the async TTS job and return the task ID.
     */
    private function submitTtsTask(string $text, string $voiceId, array $options): string|false
    {
        $payload = [
            'text' => $text,
            'model_id' => $this->modelId,
            'voice_settings' => [
                'stability' => $options['stability'] ?? 0.5,
                'similarity_boost' => $options['similarity_boost'] ?? 0.75,
            ],
        ];

        try {
            $response = Http::withHeaders([
                'xi-api-key' => $this->apiKey,
                'Content-Type' => 'application/json',
            ])
                ->timeout($this->timeout)
                ->post("{$this->baseUrl}/text-to-speech/{$voiceId}", $payload);

            if (! $response->successful()) {
                Log::error('AI33 Pro TTS submit failed.', [
                    'event' => 'AI33PRO_TTS_SUBMIT_FAILED',
                    'voice_id' => $voiceId,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);

                return false;
            }

            $data = $response->json();
            $taskId = $data['task_id'] ?? null;

            if (empty($taskId)) {
                Log::error('AI33 Pro TTS submit returned no task ID.', [
                    'event' => 'AI33PRO_TTS_NO_TASK_ID',
                    'voice_id' => $voiceId,
                    'response' => $response->body(),
                ]);

                return false;
            }

            Log::info('AI33 Pro TTS task submitted.', [
                'event' => 'AI33PRO_TTS_SUBMITTED',
                'voice_id' => $voiceId,
                'task_id' => $taskId,
                'credits_remaining' => $data['ec_remain_credits'] ?? null,
            ]);

            return $taskId;
        } catch (\Exception $e) {
            Log::error('AI33 Pro TTS submit exception.', [
                'event' => 'AI33PRO_TTS_SUBMIT_EXCEPTION',
                'voice_id' => $voiceId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Poll the task endpoint until status is "done" and return the audio URL.
     */
    private function pollForCompletion(string $taskId, string $voiceId): string|false
    {
        for ($attempt = 1; $attempt <= self::POLL_MAX_ATTEMPTS; $attempt++) {
            sleep(self::POLL_INTERVAL_SECONDS);

            try {
                $response = Http::withHeaders([
                    'xi-api-key' => $this->apiKey,
                ])
                    ->timeout(30)
                    ->get("{$this->baseUrl}/task/{$taskId}");

                if (! $response->successful()) {
                    Log::warning('AI33 Pro task poll returned error.', [
                        'event' => 'AI33PRO_POLL_ERROR',
                        'task_id' => $taskId,
                        'attempt' => $attempt,
                        'status' => $response->status(),
                    ]);

                    continue;
                }

                $data = $response->json();
                $status = $data['status'] ?? 'unknown';
                $progress = $data['progress'] ?? 0;

                Log::info('AI33 Pro task poll.', [
                    'event' => 'AI33PRO_POLL_STATUS',
                    'task_id' => $taskId,
                    'attempt' => $attempt,
                    'status' => $status,
                    'progress' => $progress,
                ]);

                if ($status === 'done') {
                    $audioUrl = $data['metadata']['audio_url'] ?? null;
                    if (empty($audioUrl)) {
                        Log::error('AI33 Pro task done but no audio URL in metadata.', [
                            'event' => 'AI33PRO_POLL_NO_AUDIO_URL',
                            'task_id' => $taskId,
                            'response' => $response->body(),
                        ]);

                        return false;
                    }

                    Log::info('AI33 Pro TTS task completed.', [
                        'event' => 'AI33PRO_TTS_DONE',
                        'task_id' => $taskId,
                        'audio_url' => $audioUrl,
                    ]);

                    return $audioUrl;
                }

                if ($status === 'failed') {
                    Log::error('AI33 Pro TTS task failed on server.', [
                        'event' => 'AI33PRO_TASK_FAILED',
                        'task_id' => $taskId,
                        'response' => $response->body(),
                    ]);

                    return false;
                }
            } catch (\Exception $e) {
                Log::warning('AI33 Pro task poll exception.', [
                    'event' => 'AI33PRO_POLL_EXCEPTION',
                    'task_id' => $taskId,
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::error('AI33 Pro TTS task polling timed out.', [
            'event' => 'AI33PRO_POLL_TIMEOUT',
            'task_id' => $taskId,
            'max_attempts' => self::POLL_MAX_ATTEMPTS,
        ]);

        return false;
    }

    /**
     * Download the final audio file from the CDN URL and return raw bytes.
     */
    private function downloadAudio(string $audioUrl, string $voiceId): string|false
    {
        try {
            $response = Http::timeout(120)->get($audioUrl);

            if (! $response->successful()) {
                Log::error('AI33 Pro audio download failed.', [
                    'event' => 'AI33PRO_AUDIO_DOWNLOAD_FAILED',
                    'audio_url' => $audioUrl,
                    'status' => $response->status(),
                ]);

                return false;
            }

            $bytes = $response->body();

            Log::info('AI33 Pro TTS audio downloaded.', [
                'event' => 'AI33PRO_TTS_SUCCESS',
                'voice_id' => $voiceId,
                'audio_bytes' => strlen($bytes),
            ]);

            return $bytes;
        } catch (\Exception $e) {
            Log::error('AI33 Pro audio download exception.', [
                'event' => 'AI33PRO_AUDIO_DOWNLOAD_EXCEPTION',
                'audio_url' => $audioUrl,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function isEnabled(): bool
    {
        return ! empty($this->apiKey);
    }
}
