<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VideoProject extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_VOICEOVER = 'voiceover';

    public const STATUS_TRANSCRIBING = 'transcribing';

    public const STATUS_CHUNKING = 'chunking';

    public const STATUS_PROMPTING = 'prompting';

    public const STATUS_GENERATING = 'generating';

    public const STATUS_DOWNLOADING = 'downloading';

    public const STATUS_TRIMMING = 'trimming';

    public const STATUS_STITCHING = 'stitching';

    public const STATUS_CAPTIONING = 'captioning';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DUBBING = 'dubbing';

    /** Pipeline type constants — determines which job branch runs after chunking. */
    public const PIPELINE_VIDEO = 'video';

    public const PIPELINE_IMAGE = 'image';

    public const PIPELINE_IMAGE_TO_VIDEO = 'image_to_video';

    /** Image → VEO3 direct (no Chrome extension): Imagen still → VEO3 API → video clip → stitch */
    public const PIPELINE_IMAGE_VIDEO_DIRECT = 'image_video_direct';

    /** Talking-head: upload Veo 3 video → TTS → time-stretch audio to match lip timing → captions */
    public const PIPELINE_TALKING_HEAD = 'talking_head';

    protected $fillable = [
        'name',
        'pipeline_type',
        'status',
        'script_text',
        'voiceover_url',
        'voiceover_duration_seconds',
        'transcript_data',
        'chunk_count',
        'baserow_row_ids',
        'baserow_table_id',
        'final_video_url',
        'talking_head_video_url',
        'reference_image_url',
        'error_message',
        'metadata',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'voiceover_duration_seconds' => 'float',
            'transcript_data' => 'array',
            'baserow_row_ids' => 'array',
            'baserow_table_id' => 'integer',
            'metadata' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * Mark the project as failed with an error message.
     */
    public function markFailed(string $errorMessage): void
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'error_message' => $errorMessage,
        ]);
    }

    /**
     * Transition to the next pipeline status.
     */
    public function transitionTo(string $status): void
    {
        $this->update(['status' => $status]);
    }
}
