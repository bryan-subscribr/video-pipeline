# Video Generation Pipeline

An async, queue-based Laravel pipeline that turns a script into a finished video:

```
Script text
    ↓
[GenerateVoiceover]       ElevenLabs TTS → voiceover.mp3 → S3
    ↓
[TranscribeVoiceover]     OpenAI Whisper → word/segment timestamps
    ↓
[CreateClipChunks]        Splits transcript → rows in Baserow
    ↓
[GenerateVeoPrompts]      Claude AI → VEO prompt per chunk → Baserow Status = pending
    ↓
[PollVeoCompletion]       Polls Baserow every 60s (up to 3 hrs) → waits for VEO Chrome extension
    ↓
[DownloadAndProcessClips] Downloads each MP4, trims to exact duration, uploads to S3
    ↓
[StitchFinalVideo]        ffmpeg concat + voiceover overlay → final.mp4 → S3
    ↓
VideoProject.status = complete, final_video_url set
```

All jobs run on the `video-pipeline` Horizon queue.

---

## Stack

- **PHP 8.4 / Laravel 12**
- **Laravel Horizon** — queue worker
- **OpenAI Whisper** — transcription with word-level timestamps
- **AI33 Pro** (ElevenLabs-compatible) — TTS
- **Baserow** — no-code database used as the VEO job queue
- **VEO Chrome Extension** — polls Baserow, generates clips, writes back video URLs
- **ffmpeg** — trim, concat, audio overlay
- **AWS S3** — file storage

---

## Directory Structure

```
app/
├── Models/
│   ├── VideoProject.php        # pipeline state machine
│   └── VeoAccount.php          # multi-account VEO pool
├── Jobs/Video/
│   ├── GenerateVoiceover.php
│   ├── TranscribeVoiceover.php
│   ├── CreateClipChunks.php
│   ├── GenerateVeoPrompts.php
│   ├── PollVeoCompletion.php
│   ├── DownloadAndProcessClips.php
│   └── StitchFinalVideo.php
├── Services/
│   ├── Ai33ProService.php      # async TTS: submit → poll → download
│   ├── BaserowService.php      # Baserow REST API wrapper
│   ├── FfmpegService.php       # ffmpeg/ffprobe wrappers
│   └── Video/
│       └── BRollPromptEngine.php  # builds the Claude B-roll prompt
└── Console/Commands/Video/
    ├── GenerateVideoCommand.php   # php artisan video:generate
    ├── VideoStatusCommand.php     # php artisan video:status
    └── RetryVideoStepCommand.php  # php artisan video:retry

database/migrations/
    ├── ..._create_video_projects_table.php
    ├── ..._add_baserow_table_id_to_video_projects_table.php
    ├── ..._create_veo_accounts_table.php
    ├── ..._add_pipeline_type_to_video_projects_table.php
    ├── ..._add_talking_head_fields_to_video_projects_table.php
    └── ..._add_reference_image_url_to_video_projects_table.php
```

---

## Installation

### 1. Drop files into an existing Laravel 12 app

Copy the contents of this repo into your Laravel project, preserving the directory structure.

### 2. Run migrations

```bash
php artisan migrate
```

### 3. Configure environment

Copy `.env.example` entries into your `.env` and fill in your credentials:

```bash
# services.php entries needed:
services.ai33pro.api_key
services.ai33pro.voice_id
services.ai33pro.model_id       # default: eleven_multilingual_v2
services.openai.api_key
services.baserow.api_token
services.baserow.base_url       # default: https://api.baserow.io
services.baserow.clip_chunks_table_id
services.google_labs.session_token
services.ffmpeg.binary_path     # default: /usr/local/bin/ffmpeg
services.ffmpeg.ffprobe_path    # default: /usr/local/bin/ffprobe
```

### 4. Add Horizon queue

In `config/horizon.php`, add the `video-pipeline` queue to a supervisor:

```php
'video-pipeline' => [
    'connection' => 'redis',
    'queue' => ['video-pipeline'],
    'balance' => 'simple',
    'processes' => 2,
    'tries' => 3,
],
```

### 5. Register commands (Laravel 12)

Commands are auto-discovered. No manual registration needed.

---

## Baserow Setup

1. Create a free account at [baserow.io](https://baserow.io)
2. Duplicate the template table (ask for the template ID) — or create a table with these fields:

| Field | Type |
|-------|------|
| Chunk Name | Text |
| Sequence Number | Number |
| Start Time | Number |
| End Time | Number |
| Script Segment | Long text |
| Mode | Text |
| Video Project | Text |
| VEO Prompt | Long text |
| Continuity Notes | Long text |
| Status | Single select: pending / processing / completed / failed |
| Retry Count | Number |
| Video_URL | URL |
| Media ID | Text |
| Completed At | Date |

3. Note the integer table ID from the URL — you'll pass it as `--table-id`.

---

## Google Labs Session Cookie

The pipeline downloads VEO clips via the [VEO Chrome Extension](https://labs.google/fx). The extension needs a valid session cookie.

**To get the cookie:**
1. Open Chrome → [labs.google/fx](https://labs.google/fx) — make sure you're logged in
2. Open DevTools (`F12`) → **Application** → **Cookies** → `https://labs.google`
3. Find `__Secure-next-auth.session-token` and copy the full value
4. Set `GOOGLE_LABS_SESSION_TOKEN=<value>` in `.env`

> The cookie typically lasts **2–4 weeks**. When it expires, `DownloadAndProcessClips` will throw a runtime error — just refresh it.

---

## Usage

### Start a new video

```bash
php artisan video:generate \
  --name="My Video Title" \
  --script-file=path/to/script.txt \
  --table-id=123456
```

**Skip TTS** (use a pre-recorded voiceover):

```bash
php artisan video:generate \
  --name="My Video Title" \
  --script-file=path/to/script.txt \
  --table-id=123456 \
  --voiceover-file=path/to/voiceover.mp3
```

**Change voice:**

```bash
php artisan video:generate ... --voice-id=<elevenlabs_voice_id>
```

### Monitor progress

```bash
php artisan video:status {id}
php artisan video:status {id} --watch   # refresh every 5s
```

### Retry a failed step

```bash
php artisan video:retry {id}              # auto-infers step from status
php artisan video:retry {id} --step=download
```

Available steps: `voiceover`, `transcribe`, `chunk`, `prompt`, `poll`, `download`, `stitch`

---

## Pipeline Statuses

```
pending → voiceover → transcribing → chunking → prompting
       → generating → downloading → trimming → stitching → complete
                                                          → failed (at any step)
```

---

## Key Design Decisions

1. **Baserow as the VEO job queue** — the Chrome extension polls Baserow for `Status=pending` rows and writes back video URLs. Laravel never calls VEO directly.
2. **Status not set until prompts are ready** — `CreateClipChunks` creates rows without `Status`; `GenerateVeoPrompts` sets `Status=pending` only after writing VEO prompts. This prevents the extension from picking up empty rows.
3. **Polling with `$this->release(60)`** — `PollVeoCompletion` releases itself back to the queue every 60 seconds instead of using a scheduled command. Up to 3 hours (180 tries).
4. **S3 as the shared file store** — voiceover, trimmed clips, and final video all live under `video-projects/{id}/` on S3.
5. **Signed URL expiry handling** — `DownloadAndProcessClips` detects 401/403/410 and re-resolves via `Media ID` field before giving up.

---

## Chunk Sizing

| Pipeline | Min | Max | Notes |
|----------|-----|-----|-------|
| `video` (VEO) | 6.5s | 8.0s | VEO 3 outputs fixed 8s clips |
| `image` | 3.0s | 5.0s | Shorter cuts for still images |
| `image_to_video` | 3.0s | 5.0s | Same as image |

To adjust: edit `VIDEO_MIN_CHUNK_SECONDS` / `VIDEO_MAX_CHUNK_SECONDS` constants in `CreateClipChunks`.

---

## Session Handoff Format

Paste this at the start of each video session:

```
Title: [your video title]

Script:
[full narration text here]

Baserow Table ID: [integer ID of the duplicated table]

Google Labs cookie: [paste __Secure-next-auth.session-token value here]
```
