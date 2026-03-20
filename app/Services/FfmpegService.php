<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

class FfmpegService
{
    private string $ffmpegPath;

    private string $ffprobePath;

    private int $timeout;

    public function __construct()
    {
        $this->ffmpegPath = (string) config('services.ffmpeg.binary_path', '/usr/local/bin/ffmpeg');
        $this->ffprobePath = (string) config('services.ffmpeg.ffprobe_path', '/usr/local/bin/ffprobe');
        $this->timeout = (int) config('services.ffmpeg.timeout', 600);
    }

    /**
     * Get the duration of a media file in seconds.
     */
    public function getMediaDuration(string $filePath): float
    {
        $process = new Process([
            $this->ffprobePath,
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $filePath,
        ]);

        $process->setTimeout($this->timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            Log::error('FFprobe duration query failed.', [
                'event' => 'FFPROBE_DURATION_FAILED',
                'file' => $filePath,
                'exit_code' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
            ]);

            throw new RuntimeException("FFprobe failed for {$filePath}: ".$process->getErrorOutput());
        }

        return (float) trim($process->getOutput());
    }

    /**
     * Trim a video clip to an exact duration starting from a given offset.
     */
    public function trimClip(string $inputPath, float $startSeconds, float $durationSeconds, string $outputPath): void
    {
        $process = new Process([
            $this->ffmpegPath,
            '-y',
            '-ss', (string) $startSeconds,
            '-i', $inputPath,
            '-t', (string) $durationSeconds,
            '-c', 'copy',
            '-avoid_negative_ts', 'make_zero',
            $outputPath,
        ]);

        $process->setTimeout($this->timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            Log::error('FFmpeg trim failed.', [
                'event' => 'FFMPEG_TRIM_FAILED',
                'input' => $inputPath,
                'start' => $startSeconds,
                'duration' => $durationSeconds,
                'exit_code' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
            ]);

            throw new RuntimeException('FFmpeg trim failed: '.$process->getErrorOutput());
        }
    }

    /**
     * Stitch multiple video clips into a single file using the concat demuxer.
     *
     * @param  array<int, string>  $clipPaths  Ordered list of clip file paths
     */
    public function stitchClips(array $clipPaths, string $outputPath): void
    {
        $listFile = tempnam(sys_get_temp_dir(), 'ffconcat_');
        if ($listFile === false) {
            throw new RuntimeException('Could not create temp file for concat list.');
        }

        try {
            $lines = [];
            foreach ($clipPaths as $path) {
                $escaped = str_replace("'", "'\\''", $path);
                $lines[] = "file '{$escaped}'";
            }
            file_put_contents($listFile, implode("\n", $lines));

            $process = new Process([
                $this->ffmpegPath,
                '-y',
                '-f', 'concat',
                '-safe', '0',
                '-i', $listFile,
                '-c', 'copy',
                $outputPath,
            ]);

            $process->setTimeout($this->timeout);
            $process->run();

            if (! $process->isSuccessful()) {
                Log::error('FFmpeg stitch failed.', [
                    'event' => 'FFMPEG_STITCH_FAILED',
                    'clip_count' => count($clipPaths),
                    'exit_code' => $process->getExitCode(),
                    'stderr' => $process->getErrorOutput(),
                ]);

                throw new RuntimeException('FFmpeg stitch failed: '.$process->getErrorOutput());
            }
        } finally {
            @unlink($listFile);
        }
    }

    /**
     * Burn ASS subtitle captions into a video file.
     * The fontsDir must contain the font file referenced in the ASS Style definition.
     */
    public function burnCaptions(string $videoPath, string $assPath, string $outputPath, string $fontsDir): void
    {
        // Escape colons and backslashes in paths for the ASS filter value
        $escapedAssPath = str_replace(['\\', ':'], ['\\\\', '\\:'], $assPath);
        $escapedFontsDir = str_replace(['\\', ':'], ['\\\\', '\\:'], $fontsDir);

        $process = new Process([
            $this->ffmpegPath,
            '-y',
            '-i', $videoPath,
            '-vf', "ass={$escapedAssPath}:fontsdir={$escapedFontsDir}",
            '-c:v', 'libx264',
            '-preset', 'fast',
            '-crf', '18',
            '-c:a', 'copy',
            $outputPath,
        ]);

        $process->setTimeout($this->timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            Log::error('FFmpeg caption burn failed.', [
                'event' => 'FFMPEG_CAPTION_BURN_FAILED',
                'video' => $videoPath,
                'ass' => $assPath,
                'exit_code' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
            ]);

            throw new RuntimeException('FFmpeg caption burn failed: '.$process->getErrorOutput());
        }
    }

    /**
     * Convert a still image into a video clip of the given duration.
     * Output is H.264 MP4 at 24fps, padded to 1920×1080 with black bars if needed.
     */
    public function imageToVideoClip(string $imagePath, float $duration, string $outputPath): void
    {
        $process = new Process([
            $this->ffmpegPath,
            '-y',
            '-loop', '1',
            '-i', $imagePath,
            '-t', (string) $duration,
            '-vf', 'scale=1920:1080:force_original_aspect_ratio=decrease,pad=1920:1080:(ow-iw)/2:(oh-ih)/2:black',
            '-c:v', 'libx264',
            '-preset', 'fast',
            '-crf', '18',
            '-r', '24',
            '-pix_fmt', 'yuv420p',
            '-an',
            $outputPath,
        ]);

        $process->setTimeout($this->timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            Log::error('FFmpeg image-to-video conversion failed.', [
                'event' => 'FFMPEG_IMAGE_TO_VIDEO_FAILED',
                'image' => $imagePath,
                'duration' => $duration,
                'exit_code' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
            ]);

            throw new RuntimeException('FFmpeg image-to-video failed: '.$process->getErrorOutput());
        }
    }

    /**
     * Time-stretch an audio file to a target duration using the atempo filter.
     * The ratio (target / source) must be achievable; atempo is chained for ratios outside [0.5, 2.0].
     *
     * @throws RuntimeException if the ratio is outside the [0.25, 4.0] safe range or ffmpeg fails
     */
    public function timeStretchAudio(string $inputPath, float $sourceDuration, float $targetDuration, string $outputPath): void
    {
        if ($sourceDuration <= 0 || $targetDuration <= 0) {
            throw new RuntimeException('Source and target durations must be positive.');
        }

        $ratio = $targetDuration / $sourceDuration;

        if ($ratio < 0.25 || $ratio > 4.0) {
            throw new RuntimeException(
                "Time-stretch ratio {$ratio} is outside the safe range [0.25, 4.0]. "
                .'Consider regenerating the TTS with a different pace.'
            );
        }

        // Build atempo filter chain — each atempo stage must be in [0.5, 2.0]
        $filters = $this->buildAtempoFilterChain($ratio);

        $process = new Process([
            $this->ffmpegPath,
            '-y',
            '-i', $inputPath,
            '-af', $filters,
            '-c:a', 'libmp3lame',
            '-q:a', '2',
            $outputPath,
        ]);

        $process->setTimeout($this->timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            Log::error('FFmpeg time-stretch failed.', [
                'event' => 'FFMPEG_TIME_STRETCH_FAILED',
                'input' => $inputPath,
                'ratio' => $ratio,
                'exit_code' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
            ]);

            throw new RuntimeException('FFmpeg time-stretch failed: '.$process->getErrorOutput());
        }

        Log::info('Audio time-stretched successfully.', [
            'event' => 'FFMPEG_TIME_STRETCH_SUCCESS',
            'source_duration' => $sourceDuration,
            'target_duration' => $targetDuration,
            'ratio' => $ratio,
        ]);
    }

    /**
     * Build a chained atempo filter string for ratios outside [0.5, 2.0].
     * E.g. ratio=0.25 → "atempo=0.5,atempo=0.5"; ratio=4.0 → "atempo=2.0,atempo=2.0"
     */
    private function buildAtempoFilterChain(float $ratio): string
    {
        $stages = [];
        $remaining = $ratio;

        while ($remaining < 0.5) {
            $stages[] = 'atempo=0.5';
            $remaining /= 0.5;
        }

        while ($remaining > 2.0) {
            $stages[] = 'atempo=2.0';
            $remaining /= 2.0;
        }

        $stages[] = 'atempo='.round($remaining, 6);

        return implode(',', $stages);
    }

    /**
     * Concatenate multiple audio files into a single output file.
     *
     * @param  array<int, string>  $audioPaths  Ordered list of audio file paths
     */
    public function concatenateAudioFiles(array $audioPaths, string $outputPath): void
    {
        if (empty($audioPaths)) {
            throw new RuntimeException('No audio files provided for concatenation.');
        }

        if (count($audioPaths) === 1) {
            copy($audioPaths[0], $outputPath);

            return;
        }

        $listFile = tempnam(sys_get_temp_dir(), 'ffaudio_');
        if ($listFile === false) {
            throw new RuntimeException('Could not create temp file for audio concat list.');
        }

        try {
            $lines = [];
            foreach ($audioPaths as $path) {
                $escaped = str_replace("'", "'\\''", $path);
                $lines[] = "file '{$escaped}'";
            }
            file_put_contents($listFile, implode("\n", $lines));

            $process = new Process([
                $this->ffmpegPath,
                '-y',
                '-f', 'concat',
                '-safe', '0',
                '-i', $listFile,
                '-c:a', 'libmp3lame',
                '-q:a', '2',
                $outputPath,
            ]);

            $process->setTimeout($this->timeout);
            $process->run();

            if (! $process->isSuccessful()) {
                Log::error('FFmpeg audio concatenation failed.', [
                    'event' => 'FFMPEG_AUDIO_CONCAT_FAILED',
                    'file_count' => count($audioPaths),
                    'exit_code' => $process->getExitCode(),
                    'stderr' => $process->getErrorOutput(),
                ]);

                throw new RuntimeException('FFmpeg audio concatenation failed: '.$process->getErrorOutput());
            }
        } finally {
            @unlink($listFile);
        }
    }

    /**
     * Overlay an audio track onto a video file, replacing existing audio.
     */
    public function overlayAudio(string $videoPath, string $audioPath, string $outputPath): void
    {
        $process = new Process([
            $this->ffmpegPath,
            '-y',
            '-i', $videoPath,
            '-i', $audioPath,
            '-c:v', 'copy',
            '-c:a', 'aac',
            '-map', '0:v:0',
            '-map', '1:a:0',
            '-shortest',
            $outputPath,
        ]);

        $process->setTimeout($this->timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            Log::error('FFmpeg audio overlay failed.', [
                'event' => 'FFMPEG_OVERLAY_FAILED',
                'video' => $videoPath,
                'audio' => $audioPath,
                'exit_code' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
            ]);

            throw new RuntimeException('FFmpeg audio overlay failed: '.$process->getErrorOutput());
        }
    }
}
