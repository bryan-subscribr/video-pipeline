---
name: video-edit-simple
description: Edit a talking-head video for YouTube from two source files — phone camera (video) and Tella screen recording (audio). Syncs the two sources, removes silences, applies color correction and professional audio mastering, and outputs a clean horizontal MP4 ready for upload. Use when user says "edit video", "clean up video", "video edit", "trim video", "process video", or provides video files to edit.
argument-hint: "[phone video file] [tella audio/video file]"
user-invocable: true
---

# Simple Video Editor — Talking Head (Dual Source)

Two source files → one YouTube-ready MP4:
- **Phone camera** → VIDEO (talking head visuals)
- **Tella screen recording** → AUDIO (higher quality mic via Tella)

Phone audio is only used for syncing, then discarded. Tella also contains Miro board video — ignored in v1, used in v2 for split-screen.

**Before starting:** Load config and read the edit script template from `references/edit_script_template.py`.

---

## Config (config.json)

All tunable settings live in `config.json`. Load it at the start of every run. If missing, create with these defaults:

```json
{
  "silence": {
    "threshold": "auto",
    "min_duration": 0.5,
    "natural_pause": 0.3,
    "tail_pad": 0.15,
    "lead_pad": 0.15,
    "auto_margin_db": 10
  },
  "color": {
    "colorbalance": "rs=0.02:gs=-0.01:bs=-0.02",
    "curves": "m='0/0 0.25/0.20 0.75/0.82 1/1'",
    "eq": "brightness=0.02:contrast=1.05:saturation=1.05"
  },
  "audio_master": {
    "highpass_hz": 80, "lowpass_hz": 14000,
    "presence_db": 3, "presence_freq": 3000,
    "warmth_db": 2, "warmth_freq": 200,
    "deesser_intensity": 0.4,
    "compressor_ratio": 3, "compressor_threshold_db": -21,
    "loudnorm_lufs": -16, "loudnorm_lra": 11, "loudnorm_tp": -1.5
  },
  "encoding": { "crf": 18, "audio_bitrate": "320k", "preset": "medium" },
  "gdrive": {
    "default_folder_id": "",
    "footage_dir": "footage"
  }
}
```

When the user says "make it less aggressive" or "boost the bass" — update config.json. Settings persist for next run.

---

## Context Management

1. Redirect all ffmpeg output to log files — don't flood context
2. Save intermediate state to disk (sync_offset.txt, segments.json, transcription.json, silence_map.json)
3. Natural breakpoints if context is heavy: after Step 2, Step 3, Step 5, Step 7

---

## Pipeline

### Step 0: Fetch Files (if not local)

If the user provides a Google Drive link or says to fetch from Drive, download the files first. Supports two modes:

**Mode A — Shared link:** User pastes a Drive link (file or folder).
```bash
# Install gdown if not present
pip install gdown -q

# Single file link (https://drive.google.com/file/d/FILE_ID/...)
gdown "https://drive.google.com/uc?id=FILE_ID" -O footage/filename.mp4

# Folder link (https://drive.google.com/drive/folders/FOLDER_ID)
gdown --folder "https://drive.google.com/drive/folders/FOLDER_ID" -O footage/
```

**Mode B — Default folder:** If `config.gdrive.default_folder_id` is set, fetch latest files from that folder automatically. User just says "edit video" and files are pulled.
```bash
gdown --folder "https://drive.google.com/drive/folders/${FOLDER_ID}" -O footage/
```

**After download:**
1. List all files in `footage/` and identify which is the phone video (usually .MP4/.MOV, largest file, or vertical resolution) and which is the Tella recording (usually .webm or smaller, screen resolution)
2. If only one file found — use as single source (both video + audio)
3. If unsure which is which — ask the user
4. Proceed to Step 1 with local file paths

**Setup:** First time Bryan uses this, set the default folder ID in config.json:
```json
"gdrive": {
  "default_folder_id": "1VsesyfbB9OH6l9tDe4TIC4r8tQMzbiAr",
  "footage_dir": "footage"
}
```
Then every future run just pulls from that folder automatically.

### Step 1: Detect Source Specs

Run ffprobe on BOTH files. For each, extract: resolution, fps, codec, duration, orientation (check rotation tag + side_data). Save to `source_specs.txt`.

**Critical:** Preserve phone video FPS — never hardcode.

### Step 2: Handle Orientation

If phone video is vertical → center-crop to 16:9 focusing on face + shoulders. Do NOT letterbox.

1. Extract reference frame: `ffmpeg -ss 5 -i PHONE -vframes 1 ref_frame.jpg`
2. Calculate crop: `crop=W:H:0:CROP_Y,scale=1920:1080:flags=lanczos`
   - For 1080x1920 source: crop 1080x608, adjust CROP_Y for face position
3. Test crop on single frame before full render
4. Save filter to `framing.txt`

If horizontal: just scale to 1920x1080 if needed.

### Step 3: Sync Phone ↔ Tella (MANDATORY)

Find `SYNC_OFFSET` where `tella_time = phone_time + SYNC_OFFSET`.

1. Extract audio from both files as WAV (16kHz mono)
2. Cross-correlate 5-second chunks at 3 spread-out timepoints using scipy
3. Measurements must agree within 0.1s — if spread > 0.1s, investigate
4. Save to `sync_offset.txt`

**Fallback:** Manual sync — identify same moment in both files, calculate offset.

```python
# Core sync function (use numpy + scipy)
from scipy.signal import correlate

def find_offset(phone, tella, phone_time, sr, chunk_sec=5, search_margin_sec=30):
    chunk_start = int(phone_time * sr)
    chunk_len = int(chunk_sec * sr)
    phone_chunk = phone[chunk_start:chunk_start + chunk_len]
    search_start = max(0, int((phone_time - search_margin_sec) * sr))
    search_end = min(len(tella), int((phone_time + search_margin_sec + chunk_sec) * sr))
    tella_search = tella[search_start:search_end]
    corr = correlate(tella_search, phone_chunk, mode='valid')
    peak = np.argmax(corr)
    tella_match_sample = search_start + peak
    return (tella_match_sample - chunk_start) / sr
```

### Step 4: Transcribe

Transcribe **Tella audio** (better quality) using faster-whisper with word-level timestamps. Save to `transcription.json`. Timestamps are in Tella time — convert to phone time via `phone_time = tella_time - SYNC_OFFSET`.

### Step 5: Detect + Map Silences

#### Smart Threshold

If `config.silence.threshold == "auto"`:
1. Run ffmpeg astats to get per-second RMS levels across the recording
2. Take bottom 10% as noise floor estimate
3. Set threshold = noise_floor + `auto_margin_db` (default 10dB)
4. Clamp between -50dB and -20dB

Higher `auto_margin_db` = more aggressive cutting. Override with fixed dB value in config if auto gives bad results.

#### Detection + Segment Building

1. Run `silencedetect` with the determined threshold on Tella file
2. Parse silence_start/end pairs into `silence_map.json`
3. Build speech segments — each segment carries BOTH `tella_start/end` AND `phone_start/end` (converted via SYNC_OFFSET)
4. Drop segments outside phone video range
5. Drop segments shorter than 0.2s
6. Save to `segments.json`

### Step 6: Color Correction

Build filter from config values:
```python
c = config['color']
COLOR = f"colorbalance={c['colorbalance']},curves={c['curves']},eq={c['eq']}"
```

**Always test on a reference frame before full render.** If footage looks warm already, reduce/skip warmth shift in config.

### Step 7: Generate Edit Script

Generate a Python script that builds the ffmpeg filter_complex. See `references/edit_script_template.py` for the full template.

Key architecture:
- Input 0 = phone file (video), Input 1 = tella file (audio)
- Each segment: `[0:v]trim` for video, `[1:a]atrim` for audio
- All segments concatenated via `concat=n=N:v=1:a=1`
- Config values for color, encoding settings
- Dynamic timeout via `--timeout` argument
- Filter complex saved to file for debugging

### Step 8: Render

#### Render Time Estimate

Before rendering, estimate time: `(output_duration × 3.0 × 1.2) + (segment_count × 0.5s)`. Set dynamic timeout = estimate × 1.5 (minimum 120s). Print human-friendly message.

#### Execute

```bash
python3 edit_script.py --timeout {calculated_timeout} 2>&1 | tee render.log
```

### Step 9: Audio Mastering

Apply AFTER visual edit. Build the chain from config:

```python
a = config['audio_master']
CHAIN = (f"highpass=f={a['highpass_hz']},lowpass=f={a['lowpass_hz']},"
         f"equalizer=f={a['presence_freq']}:t=q:w=1.5:g={a['presence_db']},"
         f"equalizer=f={a['warmth_freq']}:t=q:w=1:g={a['warmth_db']},"
         f"deesser=i={a['deesser_intensity']}:m=0.5:f=0.5:s=o,"
         f"acompressor=threshold={10**(a['compressor_threshold_db']/20):.3f}"
         f":ratio={a['compressor_ratio']}:attack=10:release=100:makeup=4,"
         f"loudnorm=I={a['loudnorm_lufs']}:LRA={a['loudnorm_lra']}:TP={a['loudnorm_tp']}")
```

Run with `-c:v copy` (only re-encodes audio, fast).

### Step 10: Verify

Check these, flag any red flags:

| Metric | Target | Red Flag |
|--------|--------|----------|
| Resolution | 1920x1080 | Anything else |
| Bitrate | 8-12 Mbps | >15 or <5 |
| Max silence | <0.6s | >0.8s |
| Loudness | -16 LUFS | Above -14 or below -18 |
| True peak | -1.5 dB | Above -1.0 |
| FPS | Matches phone | Different |
| A/V sync | Lips match | Drift or offset |

Spot-check sync: extract frame + 3s audio clip at t=10s, verify lips match speech.

---

## Rules

1. **Load config.json first** — every run
2. **Video from phone, audio from Tella** — never mix up
3. **Preserve source FPS** — detect and match, never hardcode
4. **Sync before editing** — verified offset required
5. **Silence detection on Tella audio** — that's the audio source
6. **Dual timestamps per segment** — phone_start/end AND tella_start/end
7. **Test framing + color on single frame** before full render
8. **Don't overwrite** — version output files (v2, v3)
9. **Redirect ffmpeg output** to log files
10. **Save intermediate state** to disk for resume
11. **Audio master last** — keeps video and audio edits independent
12. **Spot-check sync** in final output

---

## Future: v2 — Split Screen with Miro

The Tella file already has the Miro board as its video stream. For v2:

1. This skill → cleaned talking head (phone video + Tella audio)
2. New `/video-compose` skill → talking head + Tella video (Miro board)
3. Same sync offset carries over (Tella video + audio already in sync)
4. Layout: ~50/50 split screen, clean edge-to-edge
5. Switches to full-screen talking head for hook/emotional/closing moments
6. Audio already handled by this skill

---

## Dependencies

- **ffmpeg + ffprobe** — `brew install ffmpeg`
- **faster-whisper** — `pip install faster-whisper`
- **Python 3.8+** with stdlib (json, re, subprocess)
- **numpy, scipy** — `pip install numpy scipy` (for sync)
- **gdown** — `pip install gdown` (for Google Drive fetching)
