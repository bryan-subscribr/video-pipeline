<?php

namespace App\Jobs\Video;

use App\Models\VeoAccount;
use App\Models\VideoProject;
use App\Services\AiService;
use App\Services\BaserowService;
use App\Services\Video\BRollPromptEngine;
use App\Services\Video\VeoAccountPoolService;
use App\Services\Video\VeoApiService;
use App\Services\Video\VeoRecaptchaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Replaces the Chrome VEO extension for clip generation.
 *
 * When a VeoAccount pool is configured (active accounts in DB), clips are distributed
 * across all accounts for parallel submission (20 accounts × ~5 concurrent = ~100
 * simultaneous generations). Falls back to single-account mode via VeoApiService
 * when no pool accounts are configured.
 *
 * Steps:
 *   1. Fetch all pending Baserow chunk rows.
 *   2. Distribute across pool accounts (or single account) and submit to VEO API.
 *   3. Poll VEO API until every mediaName is SUCCESSFUL or FAILED.
 *   4. Write Video_URL + Status=completed back to Baserow for each completed clip.
 *   5. Dispatch DownloadAndProcessClips once all clips are ready.
 *
 * State persisted in VideoProject.metadata:
 *   veo_media_map          — rowId (string) → mediaName
 *   veo_account_assignments — rowId (string) → accountId (int, or 0 = single-account mode)
 *   veo_completed_row_ids  — array of resolved rowIds
 *   veo_retry_counts       — rowId → retry count
 *   veo_permanent_failures — array of permanently failed rowIds
 */
class GenerateVeoClips implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Maximum total attempts (each releases with 60s delay while polling). */
    public int $tries = 180;

    /** Job timeout per attempt (seconds). Must cover reCAPTCHA batching (~200s) + submission (~300s). */
    public int $timeout = 600;

    /** Backoff in seconds between exception-based retries (not release-based polling). */
    public array $backoff = [30, 60, 120];

    /** reCAPTCHA action for video generation. */
    private const RECAPTCHA_ACTION = 'VIDEO_GENERATION';

    /** VEO generation states. */
    private const STATE_SUCCESS = 'MEDIA_GENERATION_STATUS_SUCCESSFUL';

    private const STATE_FAILED = 'MEDIA_GENERATION_STATUS_FAILED';

    /** Sentinel accountId used when running in single-account (VeoApiService) mode. */
    private const SINGLE_ACCOUNT_ID = 0;

    public function __construct(
        protected VideoProject $videoProject
    ) {
        $this->onQueue('video-pipeline');
    }

    public function handle(
        VeoApiService $veoApi,
        VeoAccountPoolService $pool,
        VeoRecaptchaService $recaptcha,
        BaserowService $baserow,
        AiService $aiService,
    ): void {
        $tableId = $this->videoProject->baserow_table_id;
        if ($tableId === null) {
            throw new \RuntimeException('No Baserow table ID on video project.');
        }

        $rowIds = $this->videoProject->baserow_row_ids ?? [];
        if (empty($rowIds)) {
            throw new \RuntimeException('No Baserow row IDs on video project.');
        }

        // Pre-flight: validate that all pool accounts have fresh, working credentials.
        // If any account has a stale session cookie, pause and wait for manual fix.
        if (! $this->validatePoolCredentials($pool)) {
            $this->release(300); // Re-check in 5 minutes

            return;
        }

        // Pre-flight: ensure every row has a VEO Prompt before submitting anything.
        $this->ensureAllPromptsPresent($aiService, $baserow, $tableId, $rowIds);

        // Phase 1: Submit any rows that haven't been submitted yet.
        $this->submitPendingChunks($veoApi, $pool, $recaptcha, $baserow, $tableId, $rowIds);

        // Phase 2: Poll VEO API for in-flight media items.
        $done = $this->pollAndUpdateCompletedClips($veoApi, $pool, $baserow, $tableId);

        if ($done) {
            $this->videoProject->refresh();
            if ($this->videoProject->status === VideoProject::STATUS_GENERATING) {
                if ($this->videoProject->pipeline_type === VideoProject::PIPELINE_TALKING_HEAD) {
                    $this->videoProject->transitionTo(VideoProject::STATUS_DUBBING);
                    \App\Jobs\TalkingHead\DownloadAndDubTalkingHeadClips::dispatch($this->videoProject);
                } else {
                    $this->videoProject->transitionTo(VideoProject::STATUS_DOWNLOADING);
                    DownloadAndProcessClips::dispatch($this->videoProject);
                }
            }

            return;
        }

        // Still waiting — release back to queue for the next polling cycle.
        $this->release(60);
    }

    // -----------------------------------------------------------------------
    // Pre-flight: validate pool account credentials
    // -----------------------------------------------------------------------

    /**
     * Test every active pool account's session cookie against the labs.google auth endpoint.
     *
     * The session endpoint returns `"error": "ACCESS_TOKEN_REFRESH_NEEDED"` when the
     * stored cookie is too stale to obtain a valid OAuth token for the aisandbox API.
     * When this happens we pause the pipeline (release with a long delay) and store
     * details in project metadata so `video:status` can surface an actionable message.
     *
     * @return bool true = all credentials OK, false = paused awaiting manual fix
     */
    private function validatePoolCredentials(VeoAccountPoolService $pool): bool
    {
        $accounts = $pool->getActiveAccounts();

        if ($accounts->isEmpty()) {
            // Single-account mode — skip pool validation.
            return true;
        }

        $staleAccounts = [];

        foreach ($accounts as $account) {
            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'Cookie' => '__Secure-next-auth.session-token='.$account->session_token,
            ])->timeout(15)->get('https://labs.google/fx/api/auth/session');

            if (! $response->successful()) {
                $staleAccounts[] = [
                    'id' => $account->id,
                    'label' => $account->label,
                    'reason' => "Session endpoint returned HTTP {$response->status()}",
                ];

                continue;
            }

            $data = $response->json();
            $sessionError = $data['error'] ?? null;

            if ($sessionError === 'ACCESS_TOKEN_REFRESH_NEEDED' || empty($data['access_token'])) {
                $staleAccounts[] = [
                    'id' => $account->id,
                    'label' => $account->label,
                    'reason' => 'Session cookie expired — ACCESS_TOKEN_REFRESH_NEEDED',
                ];
            }
        }

        if (empty($staleAccounts)) {
            // All clear — clear any lingering auth issue from a previous pause.
            $metadata = $this->videoProject->metadata ?? [];
            if (isset($metadata['veo_auth_issues'])) {
                unset($metadata['veo_auth_issues']);
                $this->videoProject->update(['metadata' => $metadata]);
            }

            return true;
        }

        // Persist the issue details so video:status can display them.
        $metadata = $this->videoProject->metadata ?? [];
        $metadata['veo_auth_issues'] = [
            'detected_at' => now()->toIso8601String(),
            'accounts' => $staleAccounts,
        ];
        $this->videoProject->update(['metadata' => $metadata]);

        Log::error('VEO pipeline paused — stale session cookies detected. Update cookies and the pipeline will resume automatically.', [
            'event' => 'VEO_CREDENTIALS_STALE',
            'video_project_id' => $this->videoProject->id,
            'stale_accounts' => $staleAccounts,
        ]);

        return false;
    }

    // -----------------------------------------------------------------------
    // Pre-flight: ensure all rows have prompts
    // -----------------------------------------------------------------------

    /**
     * Fetch all rows from Baserow and regenerate VEO Prompts for any that are missing one.
     * Sets Status=pending on regenerated rows so they are picked up by the submission phase.
     *
     * @param  array<int, int>  $rowIds
     */
    private function ensureAllPromptsPresent(
        AiService $aiService,
        BaserowService $baserow,
        int $tableId,
        array $rowIds,
    ): void {
        $rowIdSet = array_flip($rowIds);
        $missingRows = [];
        $page = 1;

        do {
            $response = $baserow->listRows($tableId, [
                'user_field_names' => 'true',
                'size' => 200,
                'page' => $page,
            ]);

            if ($response === false || empty($response['results'])) {
                break;
            }

            foreach ($response['results'] as $row) {
                if (! isset($rowIdSet[$row['id']])) {
                    continue;
                }

                $prompt = trim((string) ($row['VEO Prompt'] ?? ''));
                if ($prompt === '') {
                    $missingRows[] = [
                        'row_id' => $row['id'],
                        'sequence' => (int) ($row['Sequence Number'] ?? 0),
                        'start_sec' => (float) ($row['Start Time'] ?? 0),
                        'end_sec' => (float) ($row['End Time'] ?? 0),
                        'script_segment' => (string) ($row['Script Segment'] ?? ''),
                    ];
                }
            }

            $page++;
        } while (! empty($response['next']));

        if (empty($missingRows)) {
            return;
        }

        usort($missingRows, fn (array $a, array $b) => $a['sequence'] <=> $b['sequence']);

        Log::warning('Found rows missing VEO Prompts — regenerating before submission.', [
            'event' => 'VEO_PROMPTS_MISSING_REGENERATING',
            'video_project_id' => $this->videoProject->id,
            'missing_count' => count($missingRows),
            'row_ids' => array_column($missingRows, 'row_id'),
        ]);

        $promptEngine = new BRollPromptEngine;
        $batches = array_chunk($missingRows, 20);

        foreach ($batches as $batch) {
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
                Log::warning('AI returned empty response regenerating missing prompts.', [
                    'event' => 'VEO_PROMPTS_REGEN_EMPTY_RESPONSE',
                    'video_project_id' => $this->videoProject->id,
                ]);

                continue;
            }

            $clipPrompts = $this->parseClipPrompts($aiResponse);
            $updates = [];

            foreach ($batch as $index => $chunk) {
                $clipPrompt = $clipPrompts[$index] ?? null;
                if ($clipPrompt === null) {
                    continue;
                }

                $prompt = trim($clipPrompt['prompt'] ?? '');
                $continuityAnchor = trim($clipPrompt['continuity_anchor'] ?? '');
                $negativePrompt = trim($clipPrompt['negative_prompt'] ?? '');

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
                        'continuity_anchor' => $clipPrompt['continuity_anchor'] ?? '',
                        'negative_prompt' => $clipPrompt['negative_prompt'] ?? '',
                    ]),
                    'Status' => 'pending',
                ];
            }

            if (! empty($updates)) {
                $baserow->batchUpdateRows($tableId, $updates);

                Log::info('Regenerated missing VEO Prompts.', [
                    'event' => 'VEO_PROMPTS_REGEN_COMPLETE',
                    'video_project_id' => $this->videoProject->id,
                    'regenerated_count' => count($updates),
                    'row_ids' => array_column($updates, 'id'),
                ]);
            }
        }
    }

    // -----------------------------------------------------------------------
    // Phase 1: Submit pending chunks
    // -----------------------------------------------------------------------

    private function submitPendingChunks(
        VeoApiService $veoApi,
        VeoAccountPoolService $pool,
        VeoRecaptchaService $recaptcha,
        BaserowService $baserow,
        int $tableId,
        array $rowIds,
    ): void {
        $mediaMap = $this->getMediaMap();

        $submittedRowIds = array_map('intval', array_keys($mediaMap));
        $pendingRowIds = array_values(array_diff($rowIds, $submittedRowIds));

        if (empty($pendingRowIds)) {
            return;
        }

        Log::info('Submitting pending VEO clip chunks.', [
            'event' => 'VEO_CLIPS_SUBMIT_START',
            'video_project_id' => $this->videoProject->id,
            'pending_count' => count($pendingRowIds),
            'attempt' => $this->attempts(),
        ]);

        // Batch-fetch all row prompts in one paginated call instead of N individual getRow() calls.
        $promptsByRowId = $this->fetchAllPrompts($baserow, $tableId, $pendingRowIds);

        // Filter out rows with no prompt.
        $submittableRowIds = array_values(array_filter(
            $pendingRowIds,
            fn (int $id) => isset($promptsByRowId[$id]) && $promptsByRowId[$id] !== ''
        ));

        if (empty($submittableRowIds)) {
            Log::warning('No rows with VEO Prompts found to submit.', [
                'event' => 'VEO_CLIPS_NO_PROMPTS',
                'video_project_id' => $this->videoProject->id,
            ]);

            return;
        }

        $accounts = $pool->getActiveAccounts();
        $accountAssignments = $this->getAccountAssignments();

        // Submit in small batches: fetch tokens for one batch, submit immediately, repeat.
        // reCAPTCHA tokens expire in ~2 minutes; pre-fetching all tokens for 130 clips
        // takes ~3 minutes, so the first tokens would already be expired by submission time.
        foreach (array_chunk($submittableRowIds, 10) as $batchIndex => $rowBatch) {
            if ($batchIndex > 0) {
                sleep(5);
            }

            $batchTokens = $recaptcha->getTokens(count($rowBatch), self::RECAPTCHA_ACTION);

            // Track every resolved token against the project for cost reporting.
            if (! empty($batchTokens)) {
                $this->incrementCapsolverTokensUsed(count($batchTokens));
            }

            // Trim batch to however many tokens were resolved.
            $rowBatch = array_slice($rowBatch, 0, count($batchTokens));

            if (empty($rowBatch)) {
                Log::warning('No reCAPTCHA tokens resolved for batch — skipping.', [
                    'event' => 'VEO_CLIPS_NO_TOKENS',
                    'video_project_id' => $this->videoProject->id,
                    'batch_index' => $batchIndex,
                ]);

                continue;
            }

            if ($accounts->isEmpty()) {
                $this->submitWithSingleAccount(
                    $veoApi, $baserow, $tableId,
                    $rowBatch, $promptsByRowId, $batchTokens,
                    $mediaMap, $accountAssignments,
                );
            } else {
                $this->submitWithPool(
                    $veoApi, $pool, $accounts, $baserow, $tableId,
                    $rowBatch, $promptsByRowId, $batchTokens,
                    $mediaMap, $accountAssignments,
                );
            }
        }

        if (empty($mediaMap)) {
            Log::warning('No clips were submitted this cycle.', [
                'event' => 'VEO_CLIPS_NONE_SUBMITTED',
                'video_project_id' => $this->videoProject->id,
            ]);
        }
    }

    /**
     * Submit clips via the single-account VeoApiService (config-based session token).
     */
    private function submitWithSingleAccount(
        VeoApiService $veoApi,
        BaserowService $baserow,
        int $tableId,
        array $submittableRowIds,
        array $promptsByRowId,
        array $recaptchaTokens,
        array &$mediaMap,
        array &$accountAssignments,
    ): void {
        $accessToken = $veoApi->getAccessToken();
        $projectId = $veoApi->getProjectId();
        $baserowUpdates = [];

        foreach ($submittableRowIds as $index => $rowId) {
            $prompt = $promptsByRowId[$rowId];
            $recaptchaToken = $recaptchaTokens[$index];

            try {
                $mediaName = $veoApi->submitTextToVideo($prompt, $accessToken, $projectId, $recaptchaToken);
                $mediaMap[(string) $rowId] = $mediaName;
                $accountAssignments[(string) $rowId] = self::SINGLE_ACCOUNT_ID;

                $baserowUpdates[] = ['id' => $rowId, 'Status' => 'processing', 'Media ID' => $mediaName];

                Log::info('VEO clip submitted (single-account).', [
                    'event' => 'VEO_CLIP_SUBMITTED',
                    'video_project_id' => $this->videoProject->id,
                    'row_id' => $rowId,
                    'media_name' => $mediaName,
                ]);
            } catch (\RuntimeException $e) {
                if (str_contains($e->getMessage(), '401') || str_contains($e->getMessage(), 'UNAUTHENTICATED')) {
                    $veoApi->invalidateAccessToken();
                    $accessToken = $veoApi->getAccessToken();
                }

                Log::error('VEO clip submission failed (single-account).', [
                    'event' => 'VEO_CLIP_SUBMIT_FAILED',
                    'video_project_id' => $this->videoProject->id,
                    'row_id' => $rowId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->saveMediaMap($mediaMap);
        $this->saveAccountAssignments($accountAssignments);

        if (! empty($baserowUpdates)) {
            $baserow->batchUpdateRows($tableId, $baserowUpdates);
        }
    }

    /**
     * Distribute and submit clips across the account pool.
     *
     * Round-robin assigns rowIds to accounts; each account submits its slice
     * independently with its own Bearer token + projectId.
     *
     * @param  Collection<int, VeoAccount>  $accounts
     */
    private function submitWithPool(
        VeoApiService $veoApi,
        VeoAccountPoolService $pool,
        Collection $accounts,
        BaserowService $baserow,
        int $tableId,
        array $submittableRowIds,
        array $promptsByRowId,
        array $recaptchaTokens,
        array &$mediaMap,
        array &$accountAssignments,
    ): void {
        $distribution = $pool->distributeClips($submittableRowIds, $accounts);
        $baserowUpdates = [];
        $tokenIndex = 0;

        Log::info('Submitting VEO clips across account pool.', [
            'event' => 'VEO_CLIPS_POOL_SUBMIT_START',
            'video_project_id' => $this->videoProject->id,
            'account_count' => $accounts->count(),
            'total_clips' => count($submittableRowIds),
        ]);

        foreach ($distribution as $accountId => $accountRowIds) {
            /** @var VeoAccount|null $account */
            $account = $accounts->firstWhere('id', $accountId);
            if ($account === null) {
                continue;
            }

            try {
                $bearer = $pool->getAccessToken($account);
                $projectId = $pool->getProjectId($account);
            } catch (\RuntimeException $e) {
                $pool->markError($account, $e->getMessage());
                Log::error('Skipping VEO account due to auth failure.', [
                    'event' => 'VEO_ACCOUNT_AUTH_FAILED',
                    'video_project_id' => $this->videoProject->id,
                    'account_id' => $accountId,
                    'account_label' => $account->label,
                    'error' => $e->getMessage(),
                ]);
                $tokenIndex += count($accountRowIds);

                continue;
            }

            $submittedCount = 0;

            foreach ($accountRowIds as $rowId) {
                $prompt = $promptsByRowId[$rowId] ?? '';
                $recaptchaToken = $recaptchaTokens[$tokenIndex++];

                try {
                    $mediaName = $veoApi->submitTextToVideo($prompt, $bearer, $projectId, $recaptchaToken);
                    $mediaMap[(string) $rowId] = $mediaName;
                    $accountAssignments[(string) $rowId] = $accountId;
                    $submittedCount++;

                    $baserowUpdates[] = ['id' => $rowId, 'Status' => 'processing', 'Media ID' => $mediaName];

                    Log::info('VEO clip submitted (pool).', [
                        'event' => 'VEO_CLIP_SUBMITTED',
                        'video_project_id' => $this->videoProject->id,
                        'row_id' => $rowId,
                        'account_id' => $accountId,
                        'media_name' => $mediaName,
                    ]);
                } catch (\RuntimeException $e) {
                    if (str_contains($e->getMessage(), '401') || str_contains($e->getMessage(), 'UNAUTHENTICATED')) {
                        $pool->invalidateAccessToken($account);
                        try {
                            $bearer = $pool->getAccessToken($account);
                        } catch (\RuntimeException $e2) {
                            $pool->markError($account, $e2->getMessage());
                            Log::error('VEO pool account deactivated after repeated 401.', [
                                'event' => 'VEO_ACCOUNT_DEACTIVATED',
                                'video_project_id' => $this->videoProject->id,
                                'account_id' => $accountId,
                                'error' => $e2->getMessage(),
                            ]);
                            break;
                        }
                    }

                    Log::error('VEO clip submission failed (pool).', [
                        'event' => 'VEO_CLIP_SUBMIT_FAILED',
                        'video_project_id' => $this->videoProject->id,
                        'row_id' => $rowId,
                        'account_id' => $accountId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($submittedCount > 0) {
                $pool->recordSubmissions($account, $submittedCount);
            }
        }

        $this->saveMediaMap($mediaMap);
        $this->saveAccountAssignments($accountAssignments);

        if (! empty($baserowUpdates)) {
            $baserow->batchUpdateRows($tableId, $baserowUpdates);
        }
    }

    /**
     * Batch-fetch VEO Prompt values for the given row IDs using paginated listRows.
     *
     * @param  array<int, int>  $rowIds
     * @return array<int, string> rowId → prompt
     */
    private function fetchAllPrompts(BaserowService $baserow, int $tableId, array $rowIds): array
    {
        $rowIdSet = array_flip($rowIds);
        $prompts = [];
        $page = 1;

        do {
            $response = $baserow->listRows($tableId, [
                'user_field_names' => 'true',
                'size' => 200,
                'page' => $page,
            ]);

            if ($response === false || empty($response['results'])) {
                break;
            }

            foreach ($response['results'] as $row) {
                if (isset($rowIdSet[$row['id']])) {
                    $prompts[(int) $row['id']] = (string) ($row['VEO Prompt'] ?? '');
                }
            }

            $page++;
        } while (! empty($response['next']) && count($prompts) < count($rowIds));

        return $prompts;
    }

    // -----------------------------------------------------------------------
    // Phase 2: Poll and update completed clips
    // -----------------------------------------------------------------------

    /**
     * Check VEO API status for all in-flight mediaNames.
     *
     * When a pool is configured, clips are grouped by their submitting account
     * so each account's bearer token is used to check its own clips.
     *
     * @return bool true when all clips are resolved (completed or permanently failed)
     */
    private function pollAndUpdateCompletedClips(
        VeoApiService $veoApi,
        VeoAccountPoolService $pool,
        BaserowService $baserow,
        int $tableId,
    ): bool {
        $mediaMap = $this->getMediaMap();

        if (empty($mediaMap)) {
            return false;
        }

        $rowIds = $this->videoProject->baserow_row_ids ?? [];
        $completedRowIds = $this->getCompletedRowIds();

        $activeMediaMap = array_filter(
            $mediaMap,
            fn (string $rowId) => ! in_array((int) $rowId, $completedRowIds),
            ARRAY_FILTER_USE_KEY
        );

        if (empty($activeMediaMap)) {
            return $this->allRowsResolved($rowIds);
        }

        Log::info('Polling VEO clip generation status.', [
            'event' => 'VEO_CLIPS_POLL',
            'video_project_id' => $this->videoProject->id,
            'in_flight' => count($activeMediaMap),
            'attempt' => $this->attempts(),
        ]);

        $accountAssignments = $this->getAccountAssignments();
        $accounts = $pool->getActiveAccounts()->keyBy('id');

        // Group active media items by account ID.
        $mediaByAccount = [];
        foreach ($activeMediaMap as $rowId => $mediaName) {
            $accountId = (int) ($accountAssignments[(string) $rowId] ?? self::SINGLE_ACCOUNT_ID);
            $mediaByAccount[$accountId][(string) $rowId] = $mediaName;
        }

        $completedCount = 0;
        $failedCount = 0;

        foreach ($mediaByAccount as $accountId => $accountActiveMediaMap) {
            if ($accountId === self::SINGLE_ACCOUNT_ID) {
                $bearer = $veoApi->getAccessToken();
                $projectId = $veoApi->getProjectId();
                $sessionCookie = null;
            } else {
                /** @var VeoAccount|null $account */
                $account = $accounts->get($accountId);
                if ($account === null) {
                    Log::warning('Pool account no longer found during polling, skipping.', [
                        'event' => 'VEO_POLL_ACCOUNT_MISSING',
                        'video_project_id' => $this->videoProject->id,
                        'account_id' => $accountId,
                    ]);

                    continue;
                }

                try {
                    $bearer = $pool->getAccessToken($account);
                    $projectId = $pool->getProjectId($account);
                    $sessionCookie = $account->session_token;
                } catch (\RuntimeException $e) {
                    $pool->markError($account, $e->getMessage());
                    Log::error('Skipping VEO account polling due to auth failure.', [
                        'event' => 'VEO_POLL_AUTH_FAILED',
                        'video_project_id' => $this->videoProject->id,
                        'account_id' => $accountId,
                        'error' => $e->getMessage(),
                    ]);

                    continue;
                }
            }

            $mediaItems = array_map(
                fn (string $mediaName) => ['name' => $mediaName, 'projectId' => $projectId],
                array_values($accountActiveMediaMap)
            );

            try {
                $statuses = $veoApi->checkVideoStatus($bearer, $mediaItems);
            } catch (\RuntimeException $e) {
                $isAuthError = str_contains($e->getMessage(), '401')
                    || str_contains($e->getMessage(), 'UNAUTHENTICATED');

                if ($isAuthError && $accountId !== self::SINGLE_ACCOUNT_ID) {
                    /** @var VeoAccount|null $account */
                    $account = $accounts->get($accountId);
                    if ($account !== null) {
                        $pool->invalidateAccessToken($account);
                        Log::warning('VEO poll 401 — bearer token invalidated, will retry next cycle.', [
                            'event' => 'VEO_POLL_TOKEN_INVALIDATED',
                            'video_project_id' => $this->videoProject->id,
                            'account_id' => $accountId,
                        ]);
                    }
                } elseif ($isAuthError) {
                    $veoApi->invalidateAccessToken();
                }

                Log::warning('VEO status check failed for account — skipping this cycle.', [
                    'event' => 'VEO_POLL_STATUS_CHECK_FAILED',
                    'video_project_id' => $this->videoProject->id,
                    'account_id' => $accountId,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            $statusByName = [];
            foreach ($statuses as $s) {
                $statusByName[$s['name']] = $s;
            }

            foreach ($accountActiveMediaMap as $rowId => $mediaName) {
                $status = $statusByName[$mediaName] ?? null;
                if ($status === null) {
                    continue;
                }

                if ($status['state'] === self::STATE_SUCCESS) {
                    $videoUrl = $status['url'];

                    if (! $videoUrl) {
                        // VEO no longer returns a download URL in the status response.
                        // Store an aisandbox: reference so DownloadAndProcessClips can
                        // fetch the bytes directly from the aisandbox media endpoint.
                        $videoUrl = 'aisandbox:'.$mediaName;
                    }

                    $updated = $baserow->updateRow($tableId, (int) $rowId, [
                        'Status' => 'completed',
                        'Video_URL' => $videoUrl,
                        'Completed At' => now()->toIso8601String(),
                    ]);

                    if ($updated === false) {
                        Log::warning('Baserow updateRow failed for completed clip — will retry next poll cycle.', [
                            'event' => 'VEO_CLIP_BASEROW_UPDATE_FAILED',
                            'video_project_id' => $this->videoProject->id,
                            'row_id' => $rowId,
                            'media_name' => $mediaName,
                        ]);

                        continue;
                    }

                    $this->addCompletedRowId((int) $rowId);
                    $completedCount++;

                    Log::info('VEO clip completed.', [
                        'event' => 'VEO_CLIP_COMPLETED',
                        'video_project_id' => $this->videoProject->id,
                        'row_id' => $rowId,
                        'media_name' => $mediaName,
                    ]);
                } elseif ($status['state'] === self::STATE_FAILED) {
                    $retryCount = $this->getRetryCount((int) $rowId);

                    if ($retryCount < 5) {
                        unset($mediaMap[$rowId]);
                        $this->incrementRetryCount((int) $rowId, $retryCount);

                        $baserow->updateRow($tableId, (int) $rowId, [
                            'Status' => 'pending',
                            'Retry Count' => $retryCount + 1,
                        ]);

                        Log::warning('VEO clip failed, queued for retry.', [
                            'event' => 'VEO_CLIP_RETRY_QUEUED',
                            'video_project_id' => $this->videoProject->id,
                            'row_id' => $rowId,
                            'retry_count' => $retryCount + 1,
                            'failure_reasons' => $status['failure_reasons'],
                        ]);
                    } else {
                        $baserow->updateRow($tableId, (int) $rowId, ['Status' => 'failed']);
                        $this->addCompletedRowId((int) $rowId);
                        $this->addPermanentlyFailedRowId((int) $rowId);
                        $failedCount++;

                        Log::error('VEO clip permanently failed.', [
                            'event' => 'VEO_CLIP_PERMANENT_FAILURE',
                            'video_project_id' => $this->videoProject->id,
                            'row_id' => $rowId,
                            'failure_reasons' => $status['failure_reasons'],
                        ]);
                    }
                }
            }
        }

        $this->saveMediaMap($mediaMap);

        Log::info('VEO poll cycle complete.', [
            'event' => 'VEO_CLIPS_POLL_CYCLE',
            'video_project_id' => $this->videoProject->id,
            'completed_this_cycle' => $completedCount,
            'failed_this_cycle' => $failedCount,
        ]);

        return $this->allRowsResolved($rowIds);
    }

    // -----------------------------------------------------------------------
    // State helpers (persisted via VideoProject.metadata)
    // -----------------------------------------------------------------------

    /** @return array<string, string> rowId (string) → mediaName */
    private function getMediaMap(): array
    {
        $this->videoProject->refresh();

        return (array) ($this->videoProject->metadata['veo_media_map'] ?? []);
    }

    /** @param array<string, string> $map */
    private function saveMediaMap(array $map): void
    {
        $metadata = $this->videoProject->metadata ?? [];
        $metadata['veo_media_map'] = $map;
        $this->videoProject->update(['metadata' => $metadata]);
    }

    /** @return array<string, int> rowId (string) → accountId */
    private function getAccountAssignments(): array
    {
        return (array) ($this->videoProject->metadata['veo_account_assignments'] ?? []);
    }

    /** @param array<string, int> $assignments */
    private function saveAccountAssignments(array $assignments): void
    {
        $metadata = $this->videoProject->metadata ?? [];
        $metadata['veo_account_assignments'] = $assignments;
        $this->videoProject->update(['metadata' => $metadata]);
    }

    /** @return array<int> */
    private function getCompletedRowIds(): array
    {
        return (array) ($this->videoProject->metadata['veo_completed_row_ids'] ?? []);
    }

    private function addCompletedRowId(int $rowId): void
    {
        $metadata = $this->videoProject->metadata ?? [];
        $completed = (array) ($metadata['veo_completed_row_ids'] ?? []);
        $completed[] = $rowId;
        $metadata['veo_completed_row_ids'] = array_unique($completed);
        $this->videoProject->update(['metadata' => $metadata]);
    }

    private function getRetryCount(int $rowId): int
    {
        $retries = (array) ($this->videoProject->metadata['veo_retry_counts'] ?? []);

        return (int) ($retries[(string) $rowId] ?? 0);
    }

    private function incrementRetryCount(int $rowId, int $current): void
    {
        $metadata = $this->videoProject->metadata ?? [];
        $retries = (array) ($metadata['veo_retry_counts'] ?? []);
        $retries[(string) $rowId] = $current + 1;
        $metadata['veo_retry_counts'] = $retries;
        $this->videoProject->update(['metadata' => $metadata]);
    }

    /** @return array<int> */
    private function getPermanentlyFailedRowIds(): array
    {
        return (array) ($this->videoProject->metadata['veo_permanent_failures'] ?? []);
    }

    /**
     * Increment the running CapSolver token count for cost reporting.
     * Each resolved token costs money regardless of whether Google accepts it.
     */
    private function incrementCapsolverTokensUsed(int $count): void
    {
        $metadata = $this->videoProject->metadata ?? [];
        $metadata['capsolver_tokens_used'] = ((int) ($metadata['capsolver_tokens_used'] ?? 0)) + $count;
        $this->videoProject->update(['metadata' => $metadata]);
    }

    /**
     * Increment the URL resolution retry counter for a row and return the new count.
     * Used to give up on a clip after repeated URL resolution failures without
     * ever storing a media: placeholder URL.
     */
    private function incrementUrlRetryCount(int $rowId): int
    {
        $metadata = $this->videoProject->metadata ?? [];
        $retries = (array) ($metadata['veo_url_retry_counts'] ?? []);
        $retries[(string) $rowId] = ((int) ($retries[(string) $rowId] ?? 0)) + 1;
        $metadata['veo_url_retry_counts'] = $retries;
        $this->videoProject->update(['metadata' => $metadata]);

        return $retries[(string) $rowId];
    }

    private function addPermanentlyFailedRowId(int $rowId): void
    {
        $metadata = $this->videoProject->metadata ?? [];
        $failed = (array) ($metadata['veo_permanent_failures'] ?? []);
        $failed[] = $rowId;
        $metadata['veo_permanent_failures'] = array_unique($failed);
        $this->videoProject->update(['metadata' => $metadata]);
    }

    private function allRowsResolved(array $rowIds): bool
    {
        $completedRowIds = $this->getCompletedRowIds();
        $totalCount = count($rowIds);

        if (count($completedRowIds) < $totalCount) {
            return false;
        }

        $permanentFailures = count($this->getPermanentlyFailedRowIds());

        if ($permanentFailures === $totalCount) {
            $this->videoProject->markFailed("{$permanentFailures} clips permanently failed VEO generation.");

            return true;
        }

        if ($permanentFailures > 0) {
            Log::warning('Some clips permanently failed but continuing with successful ones.', [
                'event' => 'VEO_CLIPS_PARTIAL_FAILURE',
                'video_project_id' => $this->videoProject->id,
                'permanent_failures' => $permanentFailures,
                'total' => $totalCount,
            ]);
        }

        return true;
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
                'event' => 'VEO_PROMPTS_REGEN_PARSE_FAILED',
                'video_project_id' => $this->videoProject->id,
                'response_preview' => mb_substr($aiResponse, 0, 500),
            ]);

            return [];
        }

        return $decoded;
    }

    // -----------------------------------------------------------------------
    // Queue lifecycle
    // -----------------------------------------------------------------------

    public function failed(\Throwable $exception): void
    {
        Log::error('VEO clip generation permanently failed.', [
            'event' => 'VEO_CLIPS_JOB_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('VEO clip generation failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:generating',
        ];
    }
}
