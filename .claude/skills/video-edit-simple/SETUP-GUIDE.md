# Video Edit Skill — Setup Guide

## 1. Install (one time)

Open Terminal and run these:

```bash
# Install Claude Code (skip if you already have it)
sudo npm install -g @anthropic-ai/claude-code

# Install video tools
brew install ffmpeg
pip install faster-whisper numpy scipy gdown
```

## 2. Set up project

```bash
mkdir -p ~/video-pipeline/.claude/skills
cd ~/video-pipeline
```

Unzip the skill file I sent you:

```bash
cp ~/Downloads/video-edit-simple.zip ~/video-pipeline/.claude/skills/
cd ~/video-pipeline/.claude/skills
unzip video-edit-simple.zip
cd ~/video-pipeline
```

## 3. Use it

Open Terminal, navigate to the project, start Claude Code:

```bash
cd ~/video-pipeline
claude
```

Then just tell it what to do. Examples:

**Local files:**
> edit these two files: footage/phone.mp4 and footage/tella.webm

**Google Drive link:**
> edit the video files from this drive folder: https://drive.google.com/drive/folders/YOUR_FOLDER_ID

**Single file (no Tella):**
> edit this video: footage/recording.mp4

## 4. What it does

- Syncs phone video + Tella audio automatically
- Removes all dead air / silences
- Color corrects (subtle warm + contrast lift)
- Masters audio to YouTube standard (-16 LUFS)
- Outputs a clean 1080p MP4

## 5. Tweak settings

After first run, a `config.json` appears in your project folder. Edit it to change:
- Silence sensitivity (`silence.auto_margin_db` — higher = more aggressive)
- Color grading (`color` section)
- Audio mastering (`audio_master` section)

Settings stick between runs.

## 6. Default Drive folder (optional)

To skip pasting links every time, edit `config.json` and add your folder ID:

```json
"gdrive": {
  "default_folder_id": "YOUR_FOLDER_ID_HERE",
  "footage_dir": "footage"
}
```

Then just say "edit video" and it pulls files automatically.

## Notes

- Phone footage can be vertical — it auto-crops to horizontal
- Output goes to `output/` folder
- If something looks off, just tell Claude Code (e.g., "the color is too warm" or "cut silences more aggressively") and it adjusts
