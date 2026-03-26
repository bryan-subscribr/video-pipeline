<?php

namespace App\Jobs\Video;

use App\Models\VideoProject;
use App\Services\FfmpegService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class AddCaptionsToVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $timeout = 900;

    public $backoff = [120, 300];

    /**
     * Target caption duration range in seconds.
     */
    private const MIN_CAPTION_SECONDS = 1.3;

    private const MAX_CAPTION_SECONDS = 3.0;

    /**
     * Max characters per line (soft limit). Lines up to MAX_LINE_CHARS_HARD are allowed.
     */
    private const MAX_LINE_CHARS_SOFT = 32;

    private const MAX_LINE_CHARS_HARD = 42;

    public function __construct(
        protected VideoProject $videoProject
    ) {
        $this->onQueue('video-pipeline');
    }

    public function handle(FfmpegService $ffmpegService): void
    {
        Log::info('Adding captions to final video.', [
            'event' => 'VIDEO_CAPTIONING_STARTED',
            'video_project_id' => $this->videoProject->id,
        ]);

        $this->videoProject->transitionTo(VideoProject::STATUS_CAPTIONING);

        $transcriptData = $this->videoProject->transcript_data;
        $words = $transcriptData['words'] ?? [];
        if (empty($words)) {
            throw new \RuntimeException('No word-level transcript data available for captioning.');
        }

        $finalVideoUrl = $this->videoProject->final_video_url;
        if (empty($finalVideoUrl)) {
            throw new \RuntimeException('No final_video_url set on project — run stitch step first.');
        }

        $fontsDir = storage_path('app/fonts');
        $fontFile = $fontsDir.'/Anton-Regular.ttf';
        if (! file_exists($fontFile)) {
            throw new \RuntimeException("Anton-Regular.ttf not found at {$fontFile}. Upload the font file to storage/app/fonts/.");
        }

        $tempDir = sys_get_temp_dir().'/video_captions_'.$this->videoProject->id;
        @mkdir($tempDir, 0755, true);

        try {
            // Download the final stitched video from S3 using a stream to avoid loading
            // the entire file into PHP memory (an 18-minute video can be 500 MB+).
            $s3Key = "video-projects/{$this->videoProject->id}/final.mp4";
            $s3Stream = Storage::disk('s3')->readStream($s3Key);
            if ($s3Stream === null) {
                throw new \RuntimeException('Could not download final.mp4 from S3 for captioning.');
            }
            $videoPath = "{$tempDir}/final.mp4";
            $localHandle = fopen($videoPath, 'w');
            stream_copy_to_stream($s3Stream, $localHandle);
            fclose($localHandle);
            fclose($s3Stream);

            // Build caption groups from word-level timestamps
            $segments = $transcriptData['segments'] ?? [];
            $captions = $this->buildCaptions($words, $segments);

            // Detect video resolution for ASS PlayRes
            [$playResX, $playResY] = $this->detectResolution($ffmpegService, $videoPath);

            // Generate ASS subtitle file
            $assPath = "{$tempDir}/captions.ass";
            file_put_contents($assPath, $this->generateAssContent($captions, $playResX, $playResY));

            // Burn captions into video
            $captionedPath = "{$tempDir}/final_captioned.mp4";
            $ffmpegService->burnCaptions($videoPath, $assPath, $captionedPath, $fontsDir);

            // Upload captioned video to S3 using a stream to avoid loading the entire
            // file into PHP memory.
            $captionedS3Path = "video-projects/{$this->videoProject->id}/final_captioned.mp4";
            $uploadHandle = fopen($captionedPath, 'r');
            Storage::disk('s3')->put($captionedS3Path, $uploadHandle);
            fclose($uploadHandle);
            $captionedUrl = Storage::disk('s3')->url($captionedS3Path);

            $this->videoProject->update([
                'final_video_url' => $captionedUrl,
                'status' => VideoProject::STATUS_COMPLETE,
                'completed_at' => now(),
            ]);

            Log::info('Captions burned and video uploaded.', [
                'event' => 'VIDEO_CAPTIONING_COMPLETED',
                'video_project_id' => $this->videoProject->id,
                'caption_count' => count($captions),
                'final_video_url' => $captionedUrl,
            ]);
        } finally {
            $this->cleanupTempDir($tempDir);
        }
    }

    /**
     * Group word-level timestamps into caption phrases.
     *
     * Display text comes from the original script (preserving punctuation, %, etc.).
     * Timing comes from Whisper word timestamps.
     * Script words are aligned to Whisper words by normalised form so that spelling,
     * capitalisation, and attached punctuation all come from the script.
     *
     * @param  array<int, array{word: string, start: float, end: float}>  $words
     * @param  array<int, array{start: float, end: float, text: string}>  $segments  (unused, kept for signature compat)
     * @return array<int, array{start: float, end: float, text: string}>
     */
    private function buildCaptions(array $words, array $segments): array
    {
        $scriptText = (string) ($this->videoProject->script_text ?? '');
        $displayWords = $scriptText !== ''
            ? $this->alignScriptWords($scriptText, $words)
            : array_map(fn ($w) => trim((string) ($w['word'] ?? '')), $words);

        $captions = [];

        $captionStart = null;
        $captionEnd = null;
        $line1 = '';
        $line2 = '';

        $flush = function () use (&$captions, &$captionStart, &$captionEnd, &$line1, &$line2): void {
            if ($captionStart === null || $line1 === '') {
                return;
            }
            $text = $line2 !== '' ? $line1.'\N'.$line2 : $line1;
            $captions[] = [
                'start' => $captionStart,
                'end' => $captionEnd,
                'text' => $text,
            ];
            $captionStart = null;
            $captionEnd = null;
            $line1 = '';
            $line2 = '';
        };

        foreach ($words as $i => $word) {
            $text = $displayWords[$i] ?? '';

            if ($text === '') {
                // Silent consumer (e.g. "percent" absorbed by "26%") — extend the
                // current caption's end time so there's no gap in display.
                if ($captionEnd !== null) {
                    $captionEnd = max($captionEnd, (float) ($word['end'] ?? 0));
                }

                continue;
            }

            $wordStart = (float) ($word['start'] ?? 0);
            $wordEnd = (float) ($word['end'] ?? 0);

            // Start a new caption group
            if ($captionStart === null) {
                $captionStart = $wordStart;
                $captionEnd = $wordEnd;
                $line1 = $text;

                if (preg_match('/[.!?]$/', $text) && ($wordEnd - $captionStart) >= self::MIN_CAPTION_SECONDS) {
                    $flush();
                }

                continue;
            }

            $duration = $wordEnd - $captionStart;

            // Flush if adding this word would exceed max duration and we're past the minimum
            if ($duration > self::MAX_CAPTION_SECONDS && ($captionEnd - $captionStart) >= self::MIN_CAPTION_SECONDS) {
                $flush();
                $captionStart = $wordStart;
                $captionEnd = $wordEnd;
                $line1 = $text;

                if (preg_match('/[.!?]$/', $text) && ($wordEnd - $captionStart) >= self::MIN_CAPTION_SECONDS) {
                    $flush();
                }

                continue;
            }

            if ($line2 === '') {
                $tryLine1 = $line1.' '.$text;
                if (mb_strlen($tryLine1) <= self::MAX_LINE_CHARS_SOFT) {
                    $line1 = $tryLine1;
                    $captionEnd = $wordEnd;
                } else {
                    $line2 = $text;
                    $captionEnd = $wordEnd;
                }
            } else {
                $tryLine2 = $line2.' '.$text;
                if (mb_strlen($tryLine2) <= self::MAX_LINE_CHARS_SOFT) {
                    $line2 = $tryLine2;
                    $captionEnd = $wordEnd;
                } else {
                    $flush();
                    $captionStart = $wordStart;
                    $captionEnd = $wordEnd;
                    $line1 = $text;
                }
            }

            if (preg_match('/[.!?]$/', $text) && ($captionEnd - $captionStart) >= self::MIN_CAPTION_SECONDS) {
                $flush();
            }
        }

        $flush();

        return $captions;
    }

    /**
     * Align original script words to Whisper word-level timestamps.
     *
     * Each script token is expanded to the spoken-word sequence TTS would produce
     * (e.g. "26%" → ["twentysix", "percent"], "30" → ["thirty"]). We build a flat
     * atom list and do a greedy forward scan against Whisper words. Only the first
     * atom of a multi-word expansion carries the display text; the rest are silent
     * consumers so that "26%" absorbs both "twenty-six" AND "percent" and only
     * "26%" is shown.
     *
     * @param  array<int, array{word: string, start: float, end: float}>  $words
     * @return array<int, string> Whisper word index → display text ('' = skip)
     */
    private function alignScriptWords(string $scriptText, array $words): array
    {
        preg_match_all('/\S+/', $scriptText, $m);
        $scriptTokens = $m[0];

        $normalize = static function (string $s): string {
            $s = mb_strtolower($s);
            $s = str_replace(['-', '\''], '', $s);

            return preg_replace('/[^a-z0-9]/', '', $s) ?? '';
        };

        // Build flat atom list — each script token expands to 1+ spoken atoms.
        // Only the first atom carries the display text; subsequent atoms are ''.
        $atoms = [];
        foreach ($scriptTokens as $token) {
            $spoken = $this->expandTokenToSpoken($token, $normalize);
            foreach ($spoken as $idx => $atom) {
                $atoms[] = ['norm' => $atom, 'display' => $idx === 0 ? $token : ''];
            }
        }

        $atomCount = count($atoms);
        $result = [];
        $atomIdx = 0;
        $lookahead = 8;

        foreach ($words as $wi => $word) {
            $wNorm = $normalize((string) ($word['word'] ?? ''));

            if ($wNorm === '' || $atomIdx >= $atomCount) {
                $result[$wi] = trim((string) ($word['word'] ?? ''));

                continue;
            }

            $matched = false;
            for ($look = 0; $look < $lookahead && ($atomIdx + $look) < $atomCount; $look++) {
                if ($atoms[$atomIdx + $look]['norm'] === $wNorm) {
                    $atomIdx += $look; // silently skip non-matching atoms
                    $result[$wi] = $atoms[$atomIdx]['display']; // '' = silent consumer
                    $atomIdx++;
                    $matched = true;
                    break;
                }
            }

            if (! $matched) {
                // Try compound match: Whisper may emit "twenty-six" as one word
                // ("twentysix" after normalize) while our atoms are ["twenty","six"].
                // Check if concatenating 2–3 consecutive atoms equals the Whisper norm.
                for ($combineLen = 2; $combineLen <= 3 && ($atomIdx + $combineLen - 1) < $atomCount; $combineLen++) {
                    $combined = '';
                    for ($k = 0; $k < $combineLen; $k++) {
                        $combined .= $atoms[$atomIdx + $k]['norm'];
                    }
                    if ($combined === $wNorm) {
                        $result[$wi] = $atoms[$atomIdx]['display']; // first atom carries the display text
                        $atomIdx += $combineLen;
                        $matched = true;
                        break;
                    }
                }
            }

            if (! $matched && preg_match('/^\d+$/', $wNorm)) {
                // Whisper emitted a raw digit (e.g. "26") but the script token is "26%"
                // or similar. Match by comparing the digit core of the atom's display text.
                for ($look = 0; $look < $lookahead && ($atomIdx + $look) < $atomCount; $look++) {
                    $displayDigits = preg_replace('/[^0-9]/', '', $atoms[$atomIdx + $look]['display']);
                    if ($displayDigits !== '' && $displayDigits === $wNorm) {
                        $atomIdx += $look;
                        $result[$wi] = $atoms[$atomIdx]['display'];
                        $atomIdx++;
                        $matched = true;
                        break;
                    }
                }
            }

            if (! $matched && preg_match('/^\d+$/', $wNorm) && class_exists(\NumberFormatter::class)) {
                // Whisper emitted a digit (e.g. "26") but script has the spelled-out word
                // (e.g. "Twenty-six"). Spell out the digit and match against atom norms.
                $speltOut = (new \NumberFormatter('en', \NumberFormatter::SPELLOUT))->format((int) $wNorm);
                if ($speltOut !== false && $speltOut !== '') {
                    $speltNorm = $normalize($speltOut);
                    for ($look = 0; $look < $lookahead && ($atomIdx + $look) < $atomCount; $look++) {
                        if ($atoms[$atomIdx + $look]['norm'] === $speltNorm) {
                            $atomIdx += $look;
                            $result[$wi] = $atoms[$atomIdx]['display'];
                            $atomIdx++;
                            $matched = true;
                            break;
                        }
                    }
                }
            }

            // After any digit match, absorb a trailing "percent" atom if Whisper swallowed
            // it into the digit (e.g. Whisper says "26" but script says "Twenty-six percent").
            // Only absorb if the next actual Whisper word is not already "percent".
            if ($matched && preg_match('/^\d+$/', $wNorm)
                && $atomIdx < $atomCount
                && $atoms[$atomIdx]['norm'] === 'percent'
                && $atoms[$atomIdx]['display'] !== ''
            ) {
                $nextWhisperNorm = '';
                for ($nw = $wi + 1; $nw < count($words); $nw++) {
                    $nextWhisperNorm = $normalize((string) ($words[$nw]['word'] ?? ''));
                    if ($nextWhisperNorm !== '') {
                        break;
                    }
                }
                if ($nextWhisperNorm !== 'percent') {
                    $result[$wi] .= ' '.$atoms[$atomIdx]['display'];
                    $atomIdx++;
                }
            }

            if (! $matched) {
                // No match found — use Whisper word as fallback.
                $result[$wi] = trim((string) ($word['word'] ?? ''));
            }
        }

        return $result;
    }

    /**
     * Expand a script token into its normalised spoken-word sequence for matching.
     *
     * Handles:
     *   "26%"   → ["twenty", "six", "percent"]  (split on hyphens)
     *   "50%"   → ["fifty", "percent"]
     *   "30"    → ["thirty"]
     *   "1,000" → ["one", "thousand"]
     *   Normal  → [normalised word]
     *
     * @return array<int, string>
     */
    private function expandTokenToSpoken(string $token, callable $normalize): array
    {
        $core = rtrim($token, '.,!?;:');
        $hasPercent = str_ends_with($core, '%');
        $numCore = str_replace([',', '%'], '', $core);

        // Integer (with optional commas and/or trailing %)
        if (preg_match('/^-?[\d,]+%?$/', $core) && is_numeric($numCore)) {
            $atoms = $this->spellOutNumber((int) $numCore, $normalize);
            if ($hasPercent) {
                $atoms[] = 'percent';
            }

            return $atoms;
        }

        // Decimal (e.g. "3.5", "6.5%")
        if (preg_match('/^-?[\d,]+\.\d+%?$/', $core) && is_numeric($numCore)) {
            $atoms = $this->spellOutNumber((float) $numCore, $normalize);
            if ($hasPercent) {
                $atoms[] = 'percent';
            }

            return $atoms;
        }

        return [$normalize($token)];
    }

    /**
     * Spell out a number using PHP's NumberFormatter (intl extension) and return
     * normalised spoken atoms. Falls back to the raw digit string on failure.
     *
     * @return array<int, string>
     */
    private function spellOutNumber(int|float $number, callable $normalize): array
    {
        if (class_exists(\NumberFormatter::class)) {
            $fmt = new \NumberFormatter('en', \NumberFormatter::SPELLOUT);
            $spoken = $fmt->format($number);
            if ($spoken !== false && $spoken !== '') {
                // Replace hyphens with spaces so "twenty-six" splits into ["twenty","six"]
                // rather than becoming the single combined atom "twentysix". This matches
                // how Whisper typically emits compound numbers as separate words.
                $spokenSplit = str_replace('-', ' ', $spoken);
                $atoms = array_values(array_filter(
                    array_map(fn ($w) => $normalize($w), explode(' ', $spokenSplit))
                ));
                if (! empty($atoms)) {
                    return $atoms;
                }
            }
        }

        // intl unavailable or failed — the number won't match Whisper but the
        // display text will still be the original script token.
        return [$normalize((string) $number)];
    }

    /**
     * Generate the ASS subtitle file content.
     *
     * @param  array<int, array{start: float, end: float, text: string}>  $captions
     */
    private function generateAssContent(array $captions, int $playResX, int $playResY): string
    {
        // Scale font size and margin relative to video height (base: 1080)
        $fontsize = (int) round(80 * $playResY / 1080);
        $marginV = (int) round(80 * $playResY / 1080);
        $outline = 5;

        $lines = [];
        $lines[] = '[Script Info]';
        $lines[] = 'ScriptType: v4.00+';
        $lines[] = "PlayResX: {$playResX}";
        $lines[] = "PlayResY: {$playResY}";
        $lines[] = 'ScaledBorderAndShadow: yes';
        $lines[] = '';
        $lines[] = '[V4+ Styles]';
        $lines[] = 'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding';
        // Alignment 2 = bottom-center. PrimaryColour white, OutlineColour black.
        $lines[] = "Style: Default,Anton-Regular,{$fontsize},&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,{$outline},0,2,40,40,{$marginV},1";
        $lines[] = '';
        $lines[] = '[Events]';
        $lines[] = 'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text';

        foreach ($captions as $caption) {
            $start = $this->formatAssTime($caption['start']);
            $end = $this->formatAssTime($caption['end']);
            $lines[] = "Dialogue: 0,{$start},{$end},Default,,0,0,0,,{$caption['text']}";
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Format seconds as ASS timecode: H:MM:SS.cc
     */
    private function formatAssTime(float $seconds): string
    {
        $hours = (int) ($seconds / 3600);
        $minutes = (int) (($seconds - $hours * 3600) / 60);
        $secs = $seconds - $hours * 3600 - $minutes * 60;
        $centiseconds = (int) round(($secs - (int) $secs) * 100);

        return sprintf('%d:%02d:%02d.%02d', $hours, $minutes, (int) $secs, $centiseconds);
    }

    /**
     * Detect video width and height using ffprobe. Falls back to 1920x1080.
     *
     * @return array{0: int, 1: int}
     */
    private function detectResolution(FfmpegService $ffmpegService, string $videoPath): array
    {
        try {
            $ffprobePath = (string) config('services.ffmpeg.ffprobe_path', '/usr/local/bin/ffprobe');
            $process = new \Symfony\Component\Process\Process([
                $ffprobePath,
                '-v', 'error',
                '-select_streams', 'v:0',
                '-show_entries', 'stream=width,height',
                '-of', 'csv=p=0',
                $videoPath,
            ]);
            $process->setTimeout(30);
            $process->run();

            if ($process->isSuccessful()) {
                $parts = explode(',', trim($process->getOutput()));
                if (count($parts) === 2 && (int) $parts[0] > 0 && (int) $parts[1] > 0) {
                    return [(int) $parts[0], (int) $parts[1]];
                }
            }
        } catch (\Throwable) {
            // Fall through to default
        }

        return [1920, 1080];
    }

    private function cleanupTempDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $files = glob($dir.'/*');
        if (is_array($files)) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('Caption burn permanently failed.', [
            'event' => 'VIDEO_CAPTIONING_FAILED',
            'video_project_id' => $this->videoProject->id,
            'error' => $exception->getMessage(),
        ]);

        $this->videoProject->markFailed('Captioning failed: '.$exception->getMessage());
    }

    public function tags(): array
    {
        return [
            'video-pipeline',
            'video-project:'.$this->videoProject->id,
            'step:captions',
        ];
    }
}
