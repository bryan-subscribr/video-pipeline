<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BaserowService
{
    private ?string $apiToken;

    private string $baseUrl;

    private int $timeout;

    public function __construct()
    {
        $this->apiToken = config('services.baserow.api_token');
        $this->baseUrl = rtrim((string) config('services.baserow.base_url', 'https://api.baserow.io'), '/');
        $this->timeout = (int) config('services.baserow.timeout', 30);
    }

    /**
     * Get the configured Clip Chunks table ID.
     */
    public function clipChunksTableId(): ?int
    {
        $id = config('services.baserow.clip_chunks_table_id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * List rows from a table with optional filtering and pagination.
     *
     * @param  array<string, mixed>  $params  Query params (page, size, filter, order_by, search, etc.)
     * @return array<string, mixed>|false
     */
    public function listRows(int $tableId, array $params = []): array|false
    {
        return $this->makeApiGetRequest("/api/database/rows/table/{$tableId}/", $params);
    }

    /**
     * Get a single row by ID.
     *
     * @return array<string, mixed>|false
     */
    public function getRow(int $tableId, int $rowId): array|false
    {
        return $this->makeApiGetRequest("/api/database/rows/table/{$tableId}/{$rowId}/", [
            'user_field_names' => 'true',
        ]);
    }

    /**
     * Create a single row.
     *
     * @param  array<string, mixed>  $data  Field name/value pairs
     * @return array<string, mixed>|false
     */
    public function createRow(int $tableId, array $data): array|false
    {
        return $this->makeApiPostRequest("/api/database/rows/table/{$tableId}/", $data, [
            'user_field_names' => 'true',
        ]);
    }

    /**
     * Update a single row.
     *
     * @param  array<string, mixed>  $data  Field name/value pairs to update
     * @return array<string, mixed>|false
     */
    public function updateRow(int $tableId, int $rowId, array $data): array|false
    {
        return $this->makeApiPatchRequest("/api/database/rows/table/{$tableId}/{$rowId}/", $data, [
            'user_field_names' => 'true',
        ]);
    }

    /**
     * Batch-create multiple rows.
     *
     * @param  array<int, array<string, mixed>>  $rows  Array of field name/value pairs
     * @return array<string, mixed>|false
     */
    public function batchCreateRows(int $tableId, array $rows): array|false
    {
        return $this->makeApiPostRequest("/api/database/rows/table/{$tableId}/batch/", [
            'items' => $rows,
        ], [
            'user_field_names' => 'true',
        ]);
    }

    /**
     * Batch-update multiple rows.
     *
     * @param  array<int, array<string, mixed>>  $items  Each item must include 'id' + field updates
     * @return array<string, mixed>|false
     */
    public function batchUpdateRows(int $tableId, array $items): array|false
    {
        return $this->makeApiPatchRequest("/api/database/rows/table/{$tableId}/batch/", [
            'items' => $items,
        ], [
            'user_field_names' => 'true',
        ]);
    }

    public function isEnabled(): bool
    {
        return ! empty($this->apiToken);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|false
     */
    private function makeApiGetRequest(string $endpoint, array $params = []): array|false
    {
        if (! $this->isEnabled()) {
            Log::info('Baserow API disabled, skipping request.', [
                'event' => 'BASEROW_API_DISABLED',
                'endpoint' => $endpoint,
            ]);

            return false;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token '.$this->apiToken,
            ])
                ->timeout($this->timeout)
                ->get($this->baseUrl.$endpoint, $params);

            if ($response->successful()) {
                return $response->json();
            }

            Log::error('Baserow API GET request failed.', [
                'event' => 'BASEROW_API_FAILED',
                'endpoint' => $endpoint,
                'params' => $params,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            return false;
        } catch (\Exception $e) {
            Log::error('Baserow API GET request exception.', [
                'event' => 'BASEROW_API_EXCEPTION',
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $queryParams
     * @return array<string, mixed>|false
     */
    private function makeApiPostRequest(string $endpoint, array $data, array $queryParams = []): array|false
    {
        if (! $this->isEnabled()) {
            Log::info('Baserow API disabled, skipping request.', [
                'event' => 'BASEROW_API_DISABLED',
                'endpoint' => $endpoint,
            ]);

            return false;
        }

        try {
            $url = $this->baseUrl.$endpoint;
            if (! empty($queryParams)) {
                $url .= '?'.http_build_query($queryParams);
            }

            $response = Http::withHeaders([
                'Authorization' => 'Token '.$this->apiToken,
                'Content-Type' => 'application/json',
            ])
                ->timeout($this->timeout)
                ->post($url, $data);

            if ($response->successful()) {
                return $response->json();
            }

            Log::error('Baserow API POST request failed.', [
                'event' => 'BASEROW_API_FAILED',
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            return false;
        } catch (\Exception $e) {
            Log::error('Baserow API POST request exception.', [
                'event' => 'BASEROW_API_EXCEPTION',
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $queryParams
     * @return array<string, mixed>|false
     */
    private function makeApiPatchRequest(string $endpoint, array $data, array $queryParams = []): array|false
    {
        if (! $this->isEnabled()) {
            Log::info('Baserow API disabled, skipping request.', [
                'event' => 'BASEROW_API_DISABLED',
                'endpoint' => $endpoint,
            ]);

            return false;
        }

        try {
            $url = $this->baseUrl.$endpoint;
            if (! empty($queryParams)) {
                $url .= '?'.http_build_query($queryParams);
            }

            $response = Http::withHeaders([
                'Authorization' => 'Token '.$this->apiToken,
                'Content-Type' => 'application/json',
            ])
                ->timeout($this->timeout)
                ->patch($url, $data);

            if ($response->successful()) {
                return $response->json();
            }

            Log::error('Baserow API PATCH request failed.', [
                'event' => 'BASEROW_API_FAILED',
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            return false;
        } catch (\Exception $e) {
            Log::error('Baserow API PATCH request exception.', [
                'event' => 'BASEROW_API_EXCEPTION',
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
