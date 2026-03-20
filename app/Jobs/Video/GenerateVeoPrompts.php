<?php

namespace App\Jobs\Video;

use App\Models\VideoProject;
use App\Services\AiService;
use App\Services\BaserowService;
use App\Services\Video\BRollPromptEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateVeoPrompts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $timeout = 3600;

    public $backoff = [120, 300];

    private const BATCH_SIZE = 20;

    public function __construct(
        protected VideoProject $videoProject
    ) {
        $this->onQueue('video-pipeline');
    }

    public function handle(AiService $aiService, BaserowService $baserowService): void
    {
        Log::info('Generating VEO prompts for clip chunks.', [
            'event' => 'VIDEO_PROMPTING_STARTED',
            'video_project_id' => $this->videoProject->id,
            'chunk_count' => $this->videoProject->chunk_count,
        ]);

        if ($this->videoProject->status !== VideoProject::STATUS_PROMPTING) {
            $this->videoProject->transitionTo(VideoProject::STATUS_PROMPTING);
        }

        $tableId = $this->videoProject->baserow_table_id;
        if ($tableId === null) {
            throw new \RuntimeException('No Baserow table ID set on this video project. Pass --table-id when generating.');
        }

        $rowIds = $this->videoProject->baserow_row_ids ?? [];
        if (empty($rowIds)) {
            throw new \RuntimeException('No Baserow row IDs found on project.');
        }

        // Batch-fetch all rows from Baserow using pagination
        $chunks = $this->fetchAllChunkData($baserowService, $tableId, $rowIds);

        if (empty($chunks)) {
            throw new \RuntimeException('Could not fetch any chunk data from Baserow.');
        }

        Log::info('Fetched chunk data from Baserow.', [
            'event' => 'VIDEO_PROMPTING_CHUNKS_FETCHED',
            'video_project_id' => $this->videoProject->id,
            'chunk_count' => count($chunks),
        ]);

        $promptEngine = new BRollPromptEngine;
        $totalUpdates = 0;
        $batches = array_chunk($chunks, self::BATCH_SIZE);

        foreach ($batches as $batchIndex => $batch) {
            $chunksBlock = $promptEngine->formatChunksBlock($batch);
            $systemPrompt = $promptEngine->buildSystemPrompt(
                $this->videoProject->script_text,
                $chunksBlock
            );

            $aiService->useGPT51();
            $rawResponse = $aiService->chat('generateVeoPrompts', [
                ['role' => 'user', 'content' => $systemPrompt],
            ], false, 0, false, 8192);

            $aiResponse = $aiService->getContent($rawResponse);
            if (empty($aiResponse)) {
                Log::warning('AI returned empty response for prompt batch.', [
                    'event' => 'VIDEO_PROMPTING_BATCH_EMPTY',
                    'video_project_id' => $this->videoProject->id,
                    'batch_index' => $batchIndex,
                ]);

                continue;
            }

            $clipPrompts = $this->parseClipPrompts($aiResponse);
            if (empty($clipPrompts)) {
                Log::warning('Could not parse clip prompts from AI response for batch.', [
                    'event' => 'VIDEO_PROMPTING_BATCH_PARSE_FAILED',
                    'video_project_id' => $this->videoProject->id,
                    'batch_index' => $batchIndex,
                    'response_preview' => mb_substr($aiResponse, 0, 200),
                ]);

                continue;
            }

            $updates = [];
            foreach ($batch as $index => $chunk) {
                $clipPrompt = $clipPrompts[$index] ?? null;
                if ($clipPrompt === null) {
                    continue;
                }

                $prompt = trim($clipPrompt['prompt'] ?? '');
                $continuityAnchor = trim($clipPrompt['continuity_anchor'] ?? '');
                $negativePrompt = trim($clipPrompt['negative_prompt'] ?? '');

                // Bake continuity anchor and negative prompt directly into VEO Prompt
                if ($continuityAnchor !== '') {
                    $prompt .= ' '.$continuityAnchor;
                }
                if ($negativePrompt !== '') {
                    $prompt .= ' --no '.$negativePrompt;
                }

                $updates[] = [
                    'id' => $chunk['row_id'],
                    'VEO Prompt' => $prompt,
                    'Continuity Notes' => json_encode([
                        'content_function' => $clipPrompt['content_function'] ?? '',
                        'visual_strategy' => $clipPrompt['visual_strategy'] ?? '',
                        'visual_mode' => $clipPrompt['visual_mode'] ?? '',
                        'information_priority' => $clipPrompt['information_priority'] ?? '',
                        'continuity_anchor' => $clipPrompt['continuity_anchor'] ?? '',
                        'negative_prompt' => $clipPrompt['negative_prompt'] ?? '',
                    ]),
                    'Status' => 'pending',
                ];
            }

            if (! empty($updates)) {
                $result = $baserowService->batchUpdateRows($tableId, $updates);
                if ($result === false) {
                    Log::warning('Failed to batch-update Baserow rows for prompt batch.', [
                        'event' => 'VIDEO_PROMPTING_BATCH_UPDATE_FAILED',
                        'video_project_id' => $this->videoProject->id,
                        'batch_index' => $batchIndex,
                    ]);
                } else {
                    $totalUpdates += count($updates);
                }
            }

            Log::info('Prompt batch completed.', [
                'event' => 'VIDEO_PROMPTING_BATCH_DONE',
                'video_project_id' => $this->videoProject->id,
                'batch_index' => $batchIndex,
                'batch_size' => count($batch),
                'prompts_written' => count($updates),
            ]);
        }

        Log::info('VEO prompts generated and written to Baserow.', [
            'event' => 'VIDEO_PROMPTING_COMPLETED',
            'video_project_id' => $this->videoProject->id,
            'total_chunks' => count($chunks),
            'rows_updated' => $totalUpdates,
            'batches' => count($batches),
        ]);

        $this->videoProject->transitionTo(VideoProject::STATUS_GENERATING);

        PollVeoCompletion::dispatch($this->videoProject);
    }

    /**
     * Fetch all chunk rows from Baserow using pagination.
     *
     * @param  array<int, int>  $rowIds
     * @return array<int, array{row_id: int, sequence: int, start_sec: float, end_sec: float, script_segment: string}>
     */
    private function fetchAllChunkData(BaserowService $baserowService, int $tableId, array $rowIds): array
    {
        $chunks = [];
        $page = 1;
        $pageSize = 200;
        $rowIdSet = array_flip($rowIds);

        do {
            $response = $baserowService->listRows($tableId, [
                'user_field_names' => 'true',
                'size' => $pageSize,
                'page' => $page,
            ]);

            if ($response === false || empty($response['results'])) {
                break;
            }

            foreach ($response['results'] as $row) {
                if (! isset($rowIdSet[$row['id']])) {
                    continue;
                }

                $chunks[] = [
                    'row_id' => $row['id'],
                    'sequence' => (int) ($row['Sequence Number'] ?? 0),
                    'start_sec' => (float) ($row['Start Time'] ?? 0),
                    'end_sec' => $this->inferEndSec($row),
                    'script_segment' => (string) ($row['Script Segment'] ?? ''),
                ];
            }

            $hasMore = ! empty($response['next']);
            $page++;
        } while ($hasMore);

        usort($chunks, fn (array $a, array $b) => $a['sequence'] <=> $b['sequence']);

        return $chunks;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function inferEndSec(array $row): float
    {
        if (isset($row['End Time']) && is_numeric($row['End Time'])) {
            return (float) $row['End Time'];
        }

        $startSec = (float) ($row['Start Time'] ?? 0);
        $text = (string) ($row['Script Segment'] ?? '');
        $wordCount = str_word_count($text);
        $estimatedDuration = max(3.0, ($wordCount / 2.5));

        return $startSec + $estimatedDuration;
    }

    /**
     * Parse the AI response JSON into an array of clip prompt objects.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseClipPrompts(string $aiResponse): array
    {
        $cleaned = preg_replace('/^```(?:json)?\s*\n?/m', '', $aiResponse);
        $cleaned = preg_replace('/\n?```\s*$/m', '', $cleaned ?? $aiResponse);
        $cleaned = trim($cleaned ?? '');

        $decoded = json_decode($cleaned, true);
        if (! is_array($decoded)) {
            Log::warning('Failed to parse AI response as JSON for VEO prompts.', [
                'event' => 'VIDEO_PROMPTING_PARSE_FAILED',
                'response_preview' => mb_substr($aiResponse, 0, 500),
            ]);

            return [];
        }

        return $decoded;
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('VEO prompt generation permanently failed.', [
            'event' => 'VIDEO_PROMPTING_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('Prompt generation failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:prompting',
        ];
    }
}
