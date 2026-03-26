<?php

namespace App\Services\Video;

use App\Models\VeoAccount;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Manages a pool of Google Labs VEO accounts.
 *
 * Each account has its own session cookie, Bearer token, and project ID.
 * Bearer tokens are cached in the DB (not Redis) so they survive queue worker restarts.
 *
 * Usage in GenerateVeoClips:
 *   $accounts = $pool->getActiveAccounts();          // all healthy accounts
 *   $token    = $pool->getAccessToken($account);     // fresh or cached bearer
 *   $project  = $pool->getProjectId($account);       // cached project ID
 *   $pool->recordSubmissions($account, $count);      // update stats
 *   $pool->markError($account, $message);            // deactivate bad account
 */
class VeoAccountPoolService
{
    private const SESSION_ENDPOINT = 'https://labs.google/fx/api/auth/session';

    private const PROJECTS_ENDPOINT = 'https://labs.google/fx/api/trpc/project.searchUserProjects';

    private const BEARER_TTL_SECONDS = 50 * 60; // 50 minutes

    /**
     * Return all active accounts, ordered by least recently used.
     *
     * @return Collection<int, VeoAccount>
     */
    public function getActiveAccounts(): Collection
    {
        return VeoAccount::active()->get();
    }

    /**
     * Return the count of active accounts.
     */
    public function activeCount(): int
    {
        return VeoAccount::where('is_active', true)->count();
    }

    /**
     * Get a fresh or cached Bearer access token for a specific account.
     *
     * @throws \RuntimeException
     */
    public function getAccessToken(VeoAccount $account): string
    {
        if ($account->hasFreshBearerToken()) {
            return (string) $account->bearer_token;
        }

        $token = $this->fetchAccessToken($account);

        $account->update([
            'bearer_token' => $token,
            'bearer_expires_at' => now()->addSeconds(self::BEARER_TTL_SECONDS),
        ]);

        Log::info('VEO account Bearer token refreshed.', [
            'event' => 'VEO_ACCOUNT_TOKEN_REFRESHED',
            'account_id' => $account->id,
            'label' => $account->label,
        ]);

        return $token;
    }

    /**
     * Get or fetch the Flow project ID for a specific account.
     *
     * @throws \RuntimeException
     */
    public function getProjectId(VeoAccount $account): string
    {
        if ($account->project_id !== null) {
            return $account->project_id;
        }

        $accessToken = $this->getAccessToken($account);
        $projectId = $this->fetchProjectId($account, $accessToken);

        $account->update(['project_id' => $projectId]);

        Log::info('VEO account project ID fetched.', [
            'event' => 'VEO_ACCOUNT_PROJECT_ID_FETCHED',
            'account_id' => $account->id,
            'label' => $account->label,
            'project_id' => $projectId,
        ]);

        return $projectId;
    }

    /**
     * Record successful submissions for an account (stats + last_used_at).
     */
    public function recordSubmissions(VeoAccount $account, int $count): void
    {
        $account->update([
            'last_used_at' => now(),
            'total_clips_submitted' => $account->total_clips_submitted + $count,
        ]);
    }

    /**
     * Mark an account as errored and deactivate it.
     */
    public function markError(VeoAccount $account, string $error): void
    {
        $account->markError($error);

        Log::warning('VEO account marked as errored.', [
            'event' => 'VEO_ACCOUNT_ERROR',
            'account_id' => $account->id,
            'label' => $account->label,
            'error' => $error,
        ]);
    }

    /**
     * Invalidate the cached Bearer token so the next call fetches a fresh one.
     */
    public function invalidateAccessToken(VeoAccount $account): void
    {
        $account->update(['bearer_token' => null, 'bearer_expires_at' => null]);
    }

    /**
     * Distribute row IDs evenly across the given accounts.
     * Returns an array indexed by account ID → array of rowIds.
     *
     * @param  array<int, int>  $rowIds
     * @param  Collection<int, VeoAccount>  $accounts
     * @return array<int, array<int, int>> accountId → rowIds[]
     */
    public function distributeClips(array $rowIds, Collection $accounts): array
    {
        if ($accounts->isEmpty()) {
            return [];
        }

        $accountList = $accounts->values();
        $distribution = [];

        foreach ($rowIds as $index => $rowId) {
            $account = $accountList[$index % $accountList->count()];
            $distribution[$account->id][] = $rowId;
        }

        return $distribution;
    }

    // -----------------------------------------------------------------------
    // Private helpers
    // -----------------------------------------------------------------------

    /**
     * @throws \RuntimeException
     */
    private function fetchAccessToken(VeoAccount $account): string
    {
        $response = Http::withHeaders([
            'Cookie' => '__Secure-next-auth.session-token='.$account->session_token,
        ])
            ->timeout(15)
            ->get(self::SESSION_ENDPOINT);

        if (! $response->successful()) {
            throw new \RuntimeException(
                "Session fetch failed for account [{$account->label}] ({$response->status()}). Cookie may be expired."
            );
        }

        $data = $response->json();
        $token = $data['access_token'] ?? null;

        if (! $token) {
            throw new \RuntimeException(
                "No access_token for account [{$account->label}]. Raw: ".mb_substr(json_encode($data) ?: '', 0, 200)
            );
        }

        return $token;
    }

    /**
     * @throws \RuntimeException
     */
    private function fetchProjectId(VeoAccount $account, string $accessToken): string
    {
        $params = json_encode(['json' => ['pageSize' => 1, 'toolName' => 'PINHOLE', 'cursor' => '']]);
        $url = self::PROJECTS_ENDPOINT.'?input='.urlencode((string) $params);

        $response = Http::withHeaders([
            'Cookie' => '__Secure-next-auth.session-token='.$account->session_token,
            'authorization' => "Bearer {$accessToken}",
        ])
            ->timeout(15)
            ->get($url);

        if (! $response->successful()) {
            throw new \RuntimeException(
                "Project ID fetch failed for account [{$account->label}] ({$response->status()})."
            );
        }

        $data = $response->json();
        $projects = $data['result']['data']['json']['result']['projects']
            ?? $data['result']['data']['json']['projects']
            ?? [];

        if (empty($projects)) {
            throw new \RuntimeException(
                "No Flow projects found for account [{$account->label}]. Visit labs.google/fx and create a project."
            );
        }

        $projectId = $projects[0]['projectId'] ?? null;
        if (! $projectId) {
            throw new \RuntimeException("Missing projectId in response for account [{$account->label}].");
        }

        return (string) $projectId;
    }
}
