<?php

namespace App\Services\Video;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Wraps the Google aisandbox-pa.googleapis.com VEO API.
 *
 * Auth flow:
 *   1. Exchange the stored __Secure-next-auth.session-token cookie for a short-lived
 *      Bearer access_token via the labs.google NextAuth session endpoint.
 *   2. Fetch the active Flow project ID once and cache it indefinitely.
 *   3. Submit text-to-video requests and poll for completion.
 */
class VeoApiService
{
    private const AISANDBOX_BASE = 'https://aisandbox-pa.googleapis.com/v1';

    private const SESSION_ENDPOINT = 'https://labs.google/fx/api/auth/session';

    private const PROJECTS_ENDPOINT = 'https://labs.google/fx/api/trpc/project.searchUserProjects';

    private const ACCESS_TOKEN_TTL = 50 * 60; // 50 minutes (tokens last ~1 hour)

    private const PROJECT_ID_TTL = 24 * 60 * 60; // 24 hours

    /** @var array<string, string> */
    private const API_HEADERS = [
        'content-type' => 'text/plain;charset=UTF-8',
        'origin' => 'https://labs.google',
        'referer' => 'https://labs.google/',
    ];

    private string $sessionCookie;

    public function __construct()
    {
        $this->sessionCookie = (string) config('services.google_labs.session_token', '');
    }

    public function isConfigured(): bool
    {
        return $this->sessionCookie !== '';
    }

    /**
     * Get a Bearer access token, using cache to avoid redundant requests.
     *
     * @throws \RuntimeException
     */
    public function getAccessToken(): string
    {
        return Cache::remember('veo_access_token', self::ACCESS_TOKEN_TTL, function (): string {
            $token = $this->fetchAccessToken();
            Log::info('VEO access token refreshed.', [
                'event' => 'VEO_AUTH_TOKEN_REFRESHED',
            ]);

            return $token;
        });
    }

    /**
     * Get the user's active Flow project ID, using cache to avoid redundant requests.
     *
     * @throws \RuntimeException
     */
    public function getProjectId(): string
    {
        return Cache::remember('veo_project_id', self::PROJECT_ID_TTL, function (): string {
            $projectId = $this->fetchProjectId();
            Log::info('VEO project ID fetched.', [
                'event' => 'VEO_PROJECT_ID_FETCHED',
                'project_id' => $projectId,
            ]);

            return $projectId;
        });
    }

    /**
     * Submit a text-to-video generation request.
     *
     * @return string The media name (e.g. "media/abc123") used for status polling
     *
     * @throws \RuntimeException
     */
    public function submitTextToVideo(
        string $prompt,
        string $accessToken,
        string $projectId,
        string $recaptchaToken,
        string $modelKey = 'veo_3_1_t2v_fast_ultra',
        string $aspectRatio = 'VIDEO_ASPECT_RATIO_LANDSCAPE',
    ): string {
        $body = [
            'mediaGenerationContext' => ['batchId' => $this->randomUuid()],
            'clientContext' => [
                'projectId' => $projectId,
                'tool' => 'PINHOLE',
                'userPaygateTier' => 'PAYGATE_TIER_TWO',
                'sessionId' => ';'.time(),
                'recaptchaContext' => [
                    'token' => $recaptchaToken,
                    'applicationType' => 'RECAPTCHA_APPLICATION_TYPE_WEB',
                ],
            ],
            'requests' => [[
                'aspectRatio' => $aspectRatio,
                'seed' => rand(0, 99999),
                'textInput' => [
                    'structuredPrompt' => [
                        'parts' => [['text' => $prompt]],
                    ],
                ],
                'videoModelKey' => $modelKey,
                'metadata' => (object) [],
            ]],
            'useV2ModelConfig' => true,
        ];

        $url = self::AISANDBOX_BASE.'/video:batchAsyncGenerateVideoText';

        Log::info('Submitting VEO text-to-video request.', [
            'event' => 'VEO_SUBMIT_STARTED',
            'model_key' => $modelKey,
            'prompt_preview' => mb_substr($prompt, 0, 80),
        ]);

        $response = $this->apiPost($url, $body, $accessToken);

        $mediaName = $response['media'][0]['name'] ?? null;
        if (! $mediaName) {
            throw new \RuntimeException(
                'VEO submission returned no media ID. Response: '.mb_substr(json_encode($response) ?: '', 0, 300)
            );
        }

        Log::info('VEO text-to-video submitted.', [
            'event' => 'VEO_SUBMIT_COMPLETE',
            'media_name' => $mediaName,
        ]);

        return $mediaName;
    }

    /**
     * Upload an image to the Flow media store and return its mediaId UUID.
     *
     * The mediaId is required by submitImageToVideo() as the startImage reference.
     *
     * @throws \RuntimeException
     */
    public function uploadImageForVideo(
        string $imageBytes,
        string $mimeType,
        string $accessToken,
        string $projectId,
    ): string {
        $extension = match ($mimeType) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        $body = [
            'clientContext' => [
                'projectId' => $projectId,
                'tool' => 'PINHOLE',
            ],
            'imageBytes' => base64_encode($imageBytes),
            'isUserUploaded' => true,
            'isHidden' => false,
            'mimeType' => $mimeType,
            'fileName' => 'reference.'.$extension,
        ];

        $url = self::AISANDBOX_BASE.'/flow/uploadImage';

        Log::info('Uploading reference image for VEO i2v.', [
            'event' => 'VEO_I2V_IMAGE_UPLOAD_STARTED',
            'mime_type' => $mimeType,
        ]);

        $response = $this->apiPost($url, $body, $accessToken);

        $mediaId = $response['media']['name'] ?? null;

        if (! $mediaId) {
            throw new \RuntimeException(
                'Image upload returned no mediaId. Response: '.mb_substr(json_encode($response) ?: '', 0, 300)
            );
        }

        Log::info('Reference image uploaded for VEO i2v.', [
            'event' => 'VEO_I2V_IMAGE_UPLOAD_COMPLETE',
            'media_id' => $mediaId,
        ]);

        return (string) $mediaId;
    }

    /**
     * Submit an image-to-video generation request.
     *
     * Requires a mediaId from uploadImageForVideo() as the start-frame reference.
     *
     * @param  string  $mediaId  UUID returned by uploadImageForVideo()
     * @param  string  $prompt   VEO director-style prompt
     * @return string            The media name used for status polling
     *
     * @throws \RuntimeException
     */
    public function submitImageToVideo(
        string $mediaId,
        string $prompt,
        string $accessToken,
        string $projectId,
        string $recaptchaToken,
        string $modelKey = 'veo_3_1_i2v_s_fast_ultra',
        string $aspectRatio = 'VIDEO_ASPECT_RATIO_LANDSCAPE',
    ): string {
        $body = [
            'mediaGenerationContext' => ['batchId' => $this->randomUuid()],
            'clientContext' => [
                'projectId' => $projectId,
                'tool' => 'PINHOLE',
                'userPaygateTier' => 'PAYGATE_TIER_TWO',
                'sessionId' => ';'.time(),
                'recaptchaContext' => [
                    'token' => $recaptchaToken,
                    'applicationType' => 'RECAPTCHA_APPLICATION_TYPE_WEB',
                ],
            ],
            'requests' => [[
                'aspectRatio' => $aspectRatio,
                'seed' => rand(0, 99999),
                'textInput' => [
                    'structuredPrompt' => [
                        'parts' => [['text' => $prompt]],
                    ],
                ],
                'startImage' => [
                    'mediaId' => $mediaId,
                    'cropCoordinates' => ['top' => 0.0, 'left' => 0.0, 'bottom' => 1.0, 'right' => 1.0],
                ],
                'videoModelKey' => $modelKey,
                'metadata' => (object) [],
            ]],
            'useV2ModelConfig' => true,
        ];

        $url = self::AISANDBOX_BASE.'/video:batchAsyncGenerateVideoStartImage';

        Log::info('Submitting VEO image-to-video request.', [
            'event' => 'VEO_I2V_SUBMIT_STARTED',
            'model_key' => $modelKey,
            'media_id' => $mediaId,
            'prompt_preview' => mb_substr($prompt, 0, 80),
        ]);

        $response = $this->apiPost($url, $body, $accessToken);

        $mediaName = $response['media'][0]['name'] ?? null;
        if (! $mediaName) {
            throw new \RuntimeException(
                'VEO i2v submission returned no media name. Response: '.mb_substr(json_encode($response) ?: '', 0, 300)
            );
        }

        Log::info('VEO image-to-video submitted.', [
            'event' => 'VEO_I2V_SUBMIT_COMPLETE',
            'media_name' => $mediaName,
        ]);

        return $mediaName;
    }

    /**
     * Poll the status of one or more in-flight VEO media items.
     *
     * @param  array<int, array{name: string, projectId: string}>  $mediaItems
     * @return array<int, array{name: string, state: string, url: string|null, error: mixed}>
     *
     * @throws \RuntimeException
     */
    public function checkVideoStatus(string $accessToken, array $mediaItems): array
    {
        $url = self::AISANDBOX_BASE.'/video:batchCheckAsyncVideoGenerationStatus';
        $response = $this->apiPost($url, ['media' => $mediaItems], $accessToken);

        return array_map(function (array $m): array {
            $video = $m['video'] ?? [];
            $gen = $video['generatedVideo'] ?? [];
            $meta = $m['mediaMetadata'] ?? [];
            $status = $meta['mediaStatus']['mediaGenerationStatus'] ?? 'UNKNOWN';

            // Try multiple paths for the URL — the response structure varies
            $url = $gen['fifeUrl']
                ?? $gen['videoUrl']
                ?? $gen['url']
                ?? $video['fifeUrl']
                ?? $m['fifeUrl']
                ?? null;

            return [
                'name' => $m['name'],
                'state' => $status,
                'url' => $url,
                'error' => $meta['mediaStatus']['error'] ?? null,
                'failure_reasons' => $meta['mediaStatus']['failureReasons'] ?? [],
            ];
        }, $response['media'] ?? []);
    }

    /**
     * Resolve a video download URL via the labs.google redirect endpoint.
     * Use when the status response does not include a direct URL.
     *
     * @param  string|null  $sessionCookie  Override the default session cookie (for multi-account pool)
     *
     * @throws \RuntimeException
     */
    public function getVideoDownloadUrl(string $mediaName, ?string $sessionCookie = null, ?string $accessToken = null): string
    {
        $sessionCookie = $sessionCookie ?? $this->sessionCookie;

        // Try bare UUID and media/-prefixed form across multiple tRPC input encodings
        $namesToTry = [$mediaName];
        if (! str_starts_with($mediaName, 'media/')) {
            $namesToTry[] = 'media/'.$mediaName;
        }

        // tRPC query endpoints accept several input encodings depending on version
        $inputEncodings = [
            fn (string $n) => ['json' => ['name' => $n]],     // tRPC v10 superjson wrapper
            fn (string $n) => ['name' => $n],                  // tRPC v9 flat
            fn (string $n) => ['json' => ['mediaName' => $n]], // alternate field name
        ];

        $accessToken = $accessToken ?? $this->getAccessToken();

        foreach ($namesToTry as $name) {
            foreach ($inputEncodings as $encode) {
                $input = urlencode(json_encode($encode($name)) ?: '');
                $url = 'https://labs.google/fx/api/trpc/media.getMediaUrlRedirect?input='.$input;

                $response = Http::withHeaders([
                    'Cookie' => '__Secure-next-auth.session-token='.$sessionCookie,
                    'authorization' => "Bearer {$accessToken}",
                    'referer' => 'https://labs.google/',
                ])
                    ->timeout(30)
                    ->withoutRedirecting()
                    ->get($url);

                if (in_array($response->status(), [301, 302, 307, 308])) {
                    $location = $response->header('Location');
                    if ($location && str_starts_with($location, 'https://')) {
                        return $location;
                    }
                }

                $body = $response->json();
                $directUrl = $body['result']['data']['json']['url']
                    ?? $body['result']['data']['json']['videoUrl']
                    ?? $body['result']['data']['json']['mediaUrl']
                    ?? null;
                if ($directUrl) {
                    return $directUrl;
                }

                if ($response->status() !== 400) {
                    // Only log non-400s (400 = wrong input format, expected during probing)
                    Log::warning('Media URL resolve attempt failed.', [
                        'event' => 'VEO_MEDIA_URL_RESOLVE_ATTEMPT_FAILED',
                        'media_name' => $name,
                        'http_status' => $response->status(),
                        'response_body' => mb_substr($response->body(), 0, 300),
                    ]);
                }
            }
        }

        throw new \RuntimeException("Could not resolve download URL for media: {$mediaName}");
    }

    /**
     * Download raw video bytes directly from the aisandbox media endpoint.
     *
     * VEO no longer returns a signed download URL in the status response.
     * The video is fetched as base64-encoded data from the media resource endpoint
     * and returned as decoded binary content.
     *
     * @param  string  $accessToken  Bearer token for the account that submitted the clip
     *
     * @throws \RuntimeException
     */
    public function downloadVideoBytes(string $mediaName, string $accessToken): string
    {
        $url = self::AISANDBOX_BASE.'/media/'.$mediaName;

        $response = Http::withHeaders([
            'authorization' => "Bearer {$accessToken}",
            'origin' => 'https://labs.google',
            'referer' => 'https://labs.google/',
        ])->timeout(120)->get($url);

        if (! $response->successful()) {
            throw new \RuntimeException(
                "Failed to fetch media bytes for {$mediaName}: HTTP {$response->status()}"
            );
        }

        $data = $response->json();
        $encoded = $data['video']['encodedVideo'] ?? null;

        if (! $encoded) {
            throw new \RuntimeException(
                "No encodedVideo in media response for {$mediaName}. Keys: ".implode(', ', array_keys($data['video'] ?? []))
            );
        }

        $bytes = base64_decode($encoded, strict: true);
        if ($bytes === false) {
            throw new \RuntimeException("Base64 decode failed for media: {$mediaName}");
        }

        return $bytes;
    }

    /**
     * Invalidate the cached access token (call when a 401 is received).
     */
    public function invalidateAccessToken(): void
    {
        Cache::forget('veo_access_token');
        Log::info('VEO access token cache invalidated.', [
            'event' => 'VEO_AUTH_TOKEN_INVALIDATED',
        ]);
    }

    // -----------------------------------------------------------------------
    // Private helpers
    // -----------------------------------------------------------------------

    /**
     * @throws \RuntimeException
     */
    private function fetchAccessToken(): string
    {
        if (! $this->isConfigured()) {
            throw new \RuntimeException('GOOGLE_LABS_SESSION_TOKEN is not configured.');
        }

        $response = Http::withHeaders([
            'Cookie' => '__Secure-next-auth.session-token='.$this->sessionCookie,
        ])
            ->timeout(15)
            ->get(self::SESSION_ENDPOINT);

        if (! $response->successful()) {
            throw new \RuntimeException(
                "VEO session fetch failed ({$response->status()}). Session cookie may be expired."
            );
        }

        $data = $response->json();
        $accessToken = $data['access_token'] ?? null;

        if (! $accessToken) {
            throw new \RuntimeException(
                'No access_token in session response. Cookie may be expired. Raw: '.
                mb_substr(json_encode($data) ?: '', 0, 200)
            );
        }

        return $accessToken;
    }

    /**
     * @throws \RuntimeException
     */
    private function fetchProjectId(): string
    {
        $accessToken = $this->getAccessToken();

        $params = json_encode(['json' => ['pageSize' => 1, 'toolName' => 'PINHOLE', 'cursor' => '']]);
        $url = self::PROJECTS_ENDPOINT.'?input='.urlencode((string) $params);

        $response = Http::withHeaders([
            'Cookie' => '__Secure-next-auth.session-token='.$this->sessionCookie,
            'authorization' => "Bearer {$accessToken}",
        ])
            ->timeout(15)
            ->get($url);

        if (! $response->successful()) {
            throw new \RuntimeException(
                "Failed to fetch VEO project ID ({$response->status()}): ".$response->body()
            );
        }

        $data = $response->json();
        $projects = $data['result']['data']['json']['result']['projects']
            ?? $data['result']['data']['json']['projects']
            ?? [];

        if (empty($projects)) {
            throw new \RuntimeException(
                'No Flow projects found. Visit labs.google/fx and create a project first.'
            );
        }

        $projectId = $projects[0]['projectId'] ?? null;
        if (! $projectId) {
            throw new \RuntimeException('Project ID missing from response: '.mb_substr(json_encode($data) ?: '', 0, 300));
        }

        return (string) $projectId;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws \RuntimeException
     */
    private function apiPost(string $url, array $body, string $accessToken): array
    {
        $response = Http::withHeaders(array_merge(self::API_HEADERS, [
            'authorization' => "Bearer {$accessToken}",
        ]))
            ->timeout(30)
            ->withBody(json_encode($body), 'text/plain;charset=UTF-8')
            ->post($url);

        if (! $response->successful()) {
            $status = $response->status();
            $body = mb_substr($response->body(), 0, 400);
            throw new \RuntimeException("VEO API error ({$status}): {$body}");
        }

        return $response->json() ?? [];
    }

    private function randomUuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xFFFF), mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0x0FFF) | 0x4000,
            mt_rand(0, 0x3FFF) | 0x8000,
            mt_rand(0, 0xFFFF), mt_rand(0, 0xFFFF), mt_rand(0, 0xFFFF)
        );
    }
}
