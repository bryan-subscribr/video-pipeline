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

class CreateClipChunks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $timeout = 120;

    public $backoff = [60];

    /**
     * Chunk duration targets for the video (VEO) pipeline.
     * VEO 3 outputs fixed 8s clips, so chunks must not exceed VIDEO_MAX_CHUNK_SECONDS.
     */
    private const VIDEO_MIN_CHUNK_SECONDS = 6.5;

    private const VIDEO_MAX_CHUNK_SECONDS = 8.0;

    /**
     * Chunk duration targets for the image (Imagen) pipeline.
     * Shorter chunks produce more frequent visual cuts appropriate for still images.
     */
    private const IMAGE_MIN_CHUNK_SECONDS = 3.0;

    private const IMAGE_MAX_CHUNK_SECONDS = 5.0;

    public function __construct(
        protected VideoProject $videoProject
    ) {
        $this->onQueue('video-pipeline');
    }

    public function handle(BaserowService $baserowService): void
    {
        Log::info('Creating clip chunks from transcript data.', [
            'event' => 'VIDEO_CHUNKING_STARTED',
            'video_project_id' => $this->videoProject->id,
        ]);

        $this->videoProject->transitionTo(VideoProject::STATUS_CHUNKING);

        $transcriptData = $this->videoProject->transcript_data;
        if (empty($transcriptData)) {
            throw new \RuntimeException('No transcript data available for chunking.');
        }

        $tableId = $this->videoProject->baserow_table_id;
        if ($tableId === null) {
            throw new \RuntimeException('No Baserow table ID set on this video project. Pass --table-id when generating.');
        }

        $segments = $transcriptData['segments'] ?? [];
        if (empty($segments)) {
            throw new \RuntimeException('Transcript contains no segments.');
        }

        // Image and image_video_direct pipelines: one chunk per sentence from the written script,
        // matched with Whisper word-level timestamps.
        // All other pipelines: merge segments by duration window.
        $sentencePipelines = [VideoProject::PIPELINE_IMAGE, VideoProject::PIPELINE_IMAGE_VIDEO_DIRECT];
        if (in_array($this->videoProject->pipeline_type, $sentencePipelines, true)) {
            $scriptText = trim((string) ($this->videoProject->script_text ?? ''));
            $chunks = $this->buildScriptAlignedSentenceChunks($scriptText, $transcriptData);
        } else {
            $useImageChunks = $this->videoProject->pipeline_type === VideoProject::PIPELINE_IMAGE_TO_VIDEO;
            $minSeconds = $useImageChunks ? self::IMAGE_MIN_CHUNK_SECONDS : self::VIDEO_MIN_CHUNK_SECONDS;
            $maxSeconds = $useImageChunks ? self::IMAGE_MAX_CHUNK_SECONDS : self::VIDEO_MAX_CHUNK_SECONDS;
            $chunks = $this->buildChunksFromSegments($segments, $minSeconds, $maxSeconds);
        }

        // Batch-create rows in Baserow (max 200 per batch per Baserow API limits)
        $allRowIds = [];
        $batches = array_chunk($chunks, 200);

        foreach ($batches as $batch) {
            $rows = [];
            foreach ($batch as $chunk) {
                $rows[] = [
                    'Chunk Name' => $chunk['chunk_name'],
                    'Sequence Number' => $chunk['sequence'],
                    'Start Time' => $chunk['start_sec'],
                    'End Time' => $chunk['end_sec'],
                    'Script Segment' => $chunk['script_segment'],
                    'Mode' => match ($this->videoProject->pipeline_type) {
                        VideoProject::PIPELINE_IMAGE => 'image',
                        VideoProject::PIPELINE_IMAGE_TO_VIDEO => 'image_to_video',
                        default => 'text',
                    },
                    'Video Project' => $this->videoProject->name,
                    // Status intentionally omitted — set to 'pending' only after prompt is filled
                    // so the extension doesn't pick up rows before prompts are ready.
                ];
            }

            $result = $baserowService->batchCreateRows($tableId, $rows);
            if ($result === false) {
                throw new \RuntimeException('Failed to batch-create rows in Baserow.');
            }

            $items = $result['items'] ?? [];
            foreach ($items as $item) {
                $allRowIds[] = $item['id'];
            }
        }

        $this->videoProject->update([
            'baserow_row_ids' => $allRowIds,
            'chunk_count' => count($chunks),
        ]);

        Log::info('Clip chunks created in Baserow.', [
            'event' => 'VIDEO_CHUNKING_COMPLETED',
            'video_project_id' => $this->videoProject->id,
            'chunk_count' => count($chunks),
            'baserow_row_count' => count($allRowIds),
        ]);

        GenerateVeoPrompts::dispatch($this->videoProject);
    }

    /**
     * Primary sentence chunker for the image pipeline.
     *
     * Splits the written script into sentences, then aligns each sentence to
     * Whisper word-level timestamps via sequential word matching.
     *
     * @param  array<string, mixed>  $transcriptData
     * @return array<int, array{chunk_name: string, sequence: int, start_sec: float, end_sec: float, script_segment: string}>
     */
    private function buildScriptAlignedSentenceChunks(string $scriptText, array $transcriptData): array
    {
        if (empty($scriptText)) {
            throw new \RuntimeException('Script text is empty — cannot build script-aligned sentence chunks.');
        }

        $sentences = $this->splitScriptIntoSentences($scriptText);
        if (empty($sentences)) {
            throw new \RuntimeException('No sentences found after splitting script text.');
        }

        $whisperWords = $this->extractWhisperWords($transcriptData);

        if (empty($whisperWords)) {
            return $this->buildSentenceChunksWithProportionalTiming($sentences, $transcriptData);
        }

        $chunks = [];
        $sequence = 1;
        $wPos = 0;
        $totalWords = count($whisperWords);

        foreach ($sentences as $sentence) {
            $scriptTokens = $this->tokenizeForAlignment($sentence);

            $sentenceStart = null;
            $sentenceEnd = null;

            foreach ($scriptTokens as $token) {
                $window = min(10, $totalWords - $wPos);
                for ($look = 0; $look < $window; $look++) {
                    $wNorm = $this->normalizeWordForAlignment($whisperWords[$wPos + $look]['word'] ?? '');
                    if ($wNorm === $token || $this->wordsAreSimilar($wNorm, $token)) {
                        $entry = $whisperWords[$wPos + $look];
                        if ($sentenceStart === null) {
                            $sentenceStart = $entry['start'];
                        }
                        $sentenceEnd = $entry['end'];
                        $wPos += $look + 1;
                        break;
                    }
                }
            }

            if ($sentenceStart === null) {
                $prevEnd = $wPos > 0 ? (float) ($whisperWords[$wPos - 1]['end'] ?? 0.0) : 0.0;
                $sentenceStart = $prevEnd;
                $sentenceEnd = $prevEnd + max(1.0, str_word_count($sentence) / 2.5);
            }

            $chunks[] = [
                'chunk_name' => sprintf('C%03d — %s', $sequence, mb_substr($sentence, 0, 40)),
                'sequence' => $sequence,
                'start_sec' => round((float) $sentenceStart, 3),
                'end_sec' => round((float) $sentenceEnd, 3),
                'script_segment' => $sentence,
            ];
            $sequence++;
        }

        return $chunks;
    }

    /**
     * Split a script into individual sentences.
     *
     * @return array<int, string>
     */
    private function splitScriptIntoSentences(string $scriptText): array
    {
        $text = preg_replace('/\r\n|\r/', "\n", $scriptText);
        $parts = preg_split('/(?<=[.!?])\s+/', trim($text ?? ''), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(
            array_map('trim', $parts ?? []),
            fn (string $s) => $s !== ''
        ));
    }

    /**
     * Flatten all word-level timestamps from every Whisper segment into a single array.
     *
     * @param  array<string, mixed>  $transcriptData
     * @return array<int, array{word: string, start: float, end: float}>
     */
    private function extractWhisperWords(array $transcriptData): array
    {
        $words = [];
        foreach ($transcriptData['segments'] ?? [] as $segment) {
            foreach ($segment['words'] ?? [] as $word) {
                $text = trim((string) ($word['word'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $words[] = [
                    'word' => $text,
                    'start' => (float) ($word['start'] ?? 0.0),
                    'end' => (float) ($word['end'] ?? 0.0),
                ];
            }
        }

        return $words;
    }

    /**
     * @return array<int, string>
     */
    private function tokenizeForAlignment(string $text): array
    {
        $normalized = strtolower($text);
        $normalized = preg_replace('/[^a-z0-9\s]/', '', $normalized);
        $tokens = preg_split('/\s+/', trim($normalized ?? ''), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter($tokens ?? []));
    }

    private function normalizeWordForAlignment(string $word): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($word));
    }

    private function wordsAreSimilar(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        $maxLen = max(strlen($a), strlen($b));
        if ($maxLen <= 2) {
            return $a === $b;
        }

        return levenshtein($a, $b) <= max(1, intdiv($maxLen, 5));
    }

    /**
     * Fallback chunker when Whisper returned no word-level timestamps.
     *
     * @param  array<int, string>  $sentences
     * @param  array<string, mixed>  $transcriptData
     * @return array<int, array{chunk_name: string, sequence: int, start_sec: float, end_sec: float, script_segment: string}>
     */
    private function buildSentenceChunksWithProportionalTiming(array $sentences, array $transcriptData): array
    {
        $totalDuration = 0.0;
        foreach ($transcriptData['segments'] ?? [] as $segment) {
            $totalDuration = max($totalDuration, (float) ($segment['end'] ?? 0.0));
        }

        $wordCounts = array_map('str_word_count', $sentences);
        $totalWords = array_sum($wordCounts);

        $chunks = [];
        $sequence = 1;
        $currentTime = 0.0;

        foreach ($sentences as $i => $sentence) {
            $wc = $wordCounts[$i];
            $duration = $totalWords > 0
                ? ($wc / $totalWords) * $totalDuration
                : max(1.5, $wc / 2.5);
            $endTime = $currentTime + $duration;

            $chunks[] = [
                'chunk_name' => sprintf('C%03d — %s', $sequence, mb_substr($sentence, 0, 40)),
                'sequence' => $sequence,
                'start_sec' => round($currentTime, 3),
                'end_sec' => round($endTime, 3),
                'script_segment' => $sentence,
            ];
            $currentTime = $endTime;
            $sequence++;
        }

        return $chunks;
    }

    /**
     * Build chunk definitions from Whisper segments, merging short segments so
     * each chunk falls within the [minSeconds, maxSeconds] window.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @return array<int, array{chunk_name: string, sequence: int, start_sec: float, end_sec: float, script_segment: string}>
     */
    private function buildChunksFromSegments(array $segments, float $minSeconds, float $maxSeconds): array
    {
        $chunks = [];
        $sequence = 1;

        $pendingStart = null;
        $pendingEnd = null;
        $pendingTexts = [];

        foreach ($segments as $segment) {
            $text = trim((string) ($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $startSec = (float) ($segment['start'] ?? 0);
            $endSec = (float) ($segment['end'] ?? 0);

            if ($pendingStart === null) {
                $pendingStart = $startSec;
            }

            $projectedDuration = $endSec - $pendingStart;

            if ($projectedDuration > $maxSeconds && ! empty($pendingTexts)) {
                $currentDuration = $pendingEnd - $pendingStart;
                if ($currentDuration >= $minSeconds) {
                    $mergedText = implode(' ', $pendingTexts);
                    $label = mb_substr($mergedText, 0, 40);
                    $chunks[] = [
                        'chunk_name' => sprintf('C%03d — %s', $sequence, $label),
                        'sequence' => $sequence,
                        'start_sec' => round($pendingStart, 3),
                        'end_sec' => round($pendingEnd, 3),
                        'script_segment' => $mergedText,
                    ];
                    $sequence++;
                    $pendingStart = $startSec;
                    $pendingEnd = $endSec;
                    $pendingTexts = [$text];

                    continue;
                }
            }

            $pendingEnd = $endSec;
            $pendingTexts[] = $text;

            if (($pendingEnd - $pendingStart) >= $minSeconds) {
                $mergedText = implode(' ', $pendingTexts);
                $label = mb_substr($mergedText, 0, 40);
                $chunks[] = [
                    'chunk_name' => sprintf('C%03d — %s', $sequence, $label),
                    'sequence' => $sequence,
                    'start_sec' => round($pendingStart, 3),
                    'end_sec' => round($pendingEnd, 3),
                    'script_segment' => $mergedText,
                ];
                $sequence++;
                $pendingStart = null;
                $pendingEnd = null;
                $pendingTexts = [];
            }
        }

        // Flush any remaining segments as the final chunk
        if (! empty($pendingTexts)) {
            $mergedText = implode(' ', $pendingTexts);
            $label = mb_substr($mergedText, 0, 40);
            $chunks[] = [
                'chunk_name' => sprintf('C%03d — %s', $sequence, $label),
                'sequence' => $sequence,
                'start_sec' => round((float) $pendingStart, 3),
                'end_sec' => round((float) $pendingEnd, 3),
                'script_segment' => $mergedText,
            ];
        }

        return $chunks;
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('Clip chunk creation permanently failed.', [
            'event' => 'VIDEO_CHUNKING_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('Chunking failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:chunking',
        ];
    }
}
