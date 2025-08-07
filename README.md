# Real-time Speech Transcription with Whisper.php

A modern web application for real-time speech-to-text transcription using OpenAI's Whisper model through the whisper.php library.

## Features

- 🎤 **Real-time transcription** with 3-second audio chunking
- 🔊 **Modern AudioWorklet processing** (fallback to ScriptProcessor)
- 📊 **Raw PCM data processing** bypassing file format limitations
- 🌙 **Modern dark UI** with responsive design
- 📱 **Cross-platform support** (desktop and mobile browsers)
- 📝 **TXT export** functionality
- 🔄 **Automatic cleanup** of temporary files
- ⚡ **High performance** using whisper.php with FFI
- 🛡️ **Comprehensive error handling**

## Technical Architecture

### Audio Processing Pipeline

The application uses a modern **Web Audio API** approach with automatic fallback:

1. **AudioWorklet (Preferred)**: Modern, efficient audio processing in a separate thread
   - High-performance real-time processing
   - Lower latency and better resource management
   - Automatically selected when supported
2. **ScriptProcessor (Fallback)**: Legacy audio processing for older browsers

   - Broader browser compatibility
   - Automatic fallback when AudioWorklet is unavailable

3. **Raw PCM Data**: Direct float32 audio samples at 16kHz
   - Bypasses all file format complications
   - Direct input to whisper.php (optimal performance)
   - No MediaRecorder chunk header issues

## Requirements

### Server Requirements

- PHP 8.1+
- FFI extension enabled
- Composer

### Supported Platforms

- Linux (x86_64 and arm64)
- macOS (Apple Silicon and Intel)
- Windows (x86_64)

### Browser Requirements

- Modern browsers supporting MediaRecorder API
- HTTPS connection (required for microphone access)
- JavaScript enabled

## Installation

### 1. Clone/Download the Project

```bash
# Clone or download the project files to your web server
# Ensure the web server can serve PHP files
```

### 2. Install Dependencies

```bash
composer install
```

### 3. Enable FFI Extension

Add to your `php.ini`:

```ini
extension=ffi
ffi.enable=1
```

**Important:** Make sure `ffi.enable` is set to `1` (or `On`), not `preload`. The preload setting restricts FFI to only preloaded libraries and will cause errors.

**Common Issue:** If you see `FFI API is restricted by "ffi.enable" configuration directive`, check your `php.ini`:

```bash
# Find your php.ini location
php --ini

# Check current FFI setting
php -i | grep "ffi.enable"

# Should show: ffi.enable => On => On
# If it shows "preload", update your php.ini
```

### 4. Install Audio Processing Libraries

whisper.php requires native audio processing libraries:

```bash
# On macOS with Homebrew
brew install libsndfile libsamplerate

# On Ubuntu/Debian
sudo apt-get install libsndfile1-dev libsamplerate0-dev

# On CentOS/RHEL
sudo yum install libsndfile-devel libsamplerate-devel
```

**What these libraries do:**

- `libsndfile`: Reads various audio file formats (WebM, WAV, OGG, etc.)
- `libsamplerate`: Converts audio to 16kHz (required by Whisper model)

### 5. Directory Permissions

Ensure these directories are writable by the web server:

```bash
chmod 755 models/
chmod 755 temp_audio/
```

### 5. Web Server Configuration

- Serve the project through a web server (Apache, Nginx, PHP built-in server)
- Ensure HTTPS is enabled for microphone access

## Usage

### Basic Usage

1. Open `index.html` in a web browser
2. Click the microphone button to start recording
3. Speak clearly into your microphone
4. See real-time transcription appear as you speak
5. Click the microphone again to stop recording
6. Export transcription as TXT file if needed

### First Run

- The Whisper `small.en` model will be automatically downloaded (~500MB)
- This is a one-time process and may take a few minutes depending on internet speed
- Subsequent runs will be much faster

## Configuration

### Model Selection

Edit `transcribe.php` to change the model:

```php
private const MODEL_NAME = 'small.en';  // Options: tiny.en, base.en, small.en, medium.en, large.en
```

### Threading

Adjust thread count in `transcribe.php`:

```php
->withNThreads(4)  // Adjust based on your server specs
```

### File Size Limits

Modify max upload size in `transcribe.php`:

```php
private const MAX_FILE_SIZE = 10 * 1024 * 1024; // 10MB
```

## Maintenance

### Automatic Cleanup

Temporary audio files are automatically cleaned up:

- Individual files deleted immediately after processing
- Old files (>1 hour) cleaned probabilistically (10% chance per request)

### Manual Cleanup

Run the cleanup utility manually:

```bash
# Clean files older than 1 hour
php cleanup.php

# Clean files older than 6 hours
php cleanup.php --max-age-hours=6

# Preview what would be deleted
php cleanup.php --dry-run

# Get help
php cleanup.php --help
```

### Scheduled Cleanup (Recommended)

Add to crontab for automatic cleanup:

```bash
# Clean every hour
0 * * * * /usr/bin/php /path/to/your/project/cleanup.php

# Clean every 6 hours
0 */6 * * * /usr/bin/php /path/to/your/project/cleanup.php --max-age-hours=2
```

## File Structure

```
whisper-tts/
├── index.html              # Frontend interface
├── app.js                  # JavaScript application logic
├── transcribe.php          # Backend transcription endpoint
├── health.php              # System health check endpoint
├── cleanup.php             # Cleanup utility script
├── composer.json           # PHP dependencies
├── models/                 # Whisper models (auto-created)
├── temp_audio/            # Temporary audio files (auto-created)
└── vendor/                # Composer dependencies
```

## API Endpoints

### POST /transcribe.php

Process audio chunks and return transcription.

**Request:**

- Method: POST
- Content-Type: multipart/form-data
- Body: audio file + chunkId

**Response:**

```json
{
  "success": true,
  "transcription": "Hello world",
  "chunkId": "1"
}
```

### GET /health.php

Check system health and configuration.

**Response:**

```json
{
  "status": "healthy",
  "timestamp": "2024-01-01T12:00:00+00:00",
  "checks": {
    "php_version": "8.2.0",
    "ffi_enabled": true,
    "models_dir_exists": true,
    "models_dir_writable": true,
    "temp_audio_dir_exists": true,
    "temp_audio_dir_writable": true,
    "whisper_class_exists": true,
    "model_loader_exists": true
  }
}
```

## Troubleshooting

### FFI Extension Not Enabled

```bash
# Check if FFI is enabled
php -m | grep FFI

# Check FFI configuration
php -i | grep "ffi.enable"
```

**If FFI extension is missing:**

```ini
# Add to php.ini:
extension=ffi
ffi.enable=1
```

**If you see "FFI API is restricted" error:**

- Your `ffi.enable` is likely set to `preload` instead of `1`
- Update your `php.ini` file:

```bash
# Find php.ini location
php --ini

# Change from: ;ffi.enable=preload
# Change to:   ffi.enable=1
```

**Common FFI Issues:**

- `ffi.enable=preload` → Only allows preloaded libraries (won't work)
- `ffi.enable=1` or `ffi.enable=On` → Full FFI access (required)
- After changing php.ini, restart your web server

### Model Download Issues

- Ensure internet connectivity
- Check disk space (~500MB needed for small.en model)
- Verify write permissions on `models/` directory

### Microphone Access Denied

- Ensure HTTPS connection
- Check browser permissions
- Try refreshing the page and allowing microphone access

### Performance Issues

- Adjust thread count based on server CPU cores
- Consider using a smaller model (tiny.en) for faster processing
- Ensure adequate RAM (4GB+ recommended)

### Browser Compatibility

- Use modern browsers (Chrome 53+, Firefox 36+, Safari 11+)
- Ensure JavaScript is enabled
- Check browser console for errors

### Audio Format Issues

If you see "Unsupported file type" errors:

- This can happen when browsers report different MIME types for audio files
- Common MIME types encountered: `audio/webm`, `video/webm`, `application/octet-stream`
- The app supports WebM, WAV, OGG, MP4, MP3, and M4A formats
- File extension is used as fallback validation for generic MIME types

### Audio Processing Errors

**If you see "Format not recognised" or "Failed to open file" errors:**

- Missing audio processing libraries - install `libsndfile` and `libsamplerate`
- On macOS: `brew install libsndfile libsamplerate`
- These libraries are required for reading audio files and converting sample rates
- Restart your web server after installing the libraries

## Development

### Testing the Setup

```bash
# Check health status
php health.php

# Test cleanup utility
php cleanup.php --dry-run
```

### Logs

Check error logs for debugging:

- PHP error log
- Web server error log
- Browser console for frontend issues

## License

This project uses the whisper.php library which is licensed under the MIT License.

## Acknowledgments

- [whisper.php](https://github.com/CodeWithKyrian/whisper.php) - PHP binding for Whisper
- [OpenAI Whisper](https://github.com/openai/whisper) - Original speech recognition model
