# Real-time Speech Transcription Application Prompt

## Objective

Build a real-time speech transcription web application using whisper.php library where users can click a microphone button and see their speech transcribed to text with accurate punctuation in near real-time (2-5 second chunks).

## Required Library

**https://github.com/CodeWithKyrian/whisper.php**

- Use Composer: `composer require codewithkyrian/whisper.php`
- Requires FFI extension enabled in php.ini: `extension = ffi`

## Core Technical Implementation

### Backend (PHP)

- Use **HIGH-LEVEL API** for simplicity:
  ```php
  $whisper = Whisper::fromPretrained('small.en', baseDir: __DIR__.'/models');
  ```
- Auto-download model using:
  ```php
  $modelPath = ModelLoader::loadModel('small.en', __DIR__.'/models');
  ```
- Use built-in audio helper:
  ```php
  $pcm = readAudio($audioPath);
  ```
- Process each 2-5 second audio chunk individually
- Return JSON response with transcription text for each chunk

### Frontend (JavaScript)

- **Use Fetch API** (not XMLHttpRequest) for all server communication
- Implement **2-5 second audio chunking** for near real-time transcription
- Send each chunk immediately to backend via fetch POST request
- Display transcription results as they arrive from each chunk

## Audio Processing Pipeline

### Real-time Chunking Architecture:

```
Browser MediaRecorder → 2-5 sec chunks → Fetch API → PHP Backend
                                                            ↓
Frontend Display ← JSON Response ← whisper.php ← readAudio()
```

### Implementation Details:

1. **Continuous recording with auto-chunking**: User clicks once to start, system automatically creates 2-5 second chunks while recording continues
2. **Send each chunk via Fetch API** to PHP endpoint while next chunk is being recorded
3. **PHP processes each chunk individually** using whisper.php
4. **Return transcription** for that specific chunk
5. **Append results** to frontend display in real-time
6. **User clicks again to stop** the entire recording session

## Frontend Requirements

### UI Components:

- Microphone button with clear visual states (idle/recording/processing)
- Real-time text display area that updates as chunks are processed
- Visual recording indicator (pulsing animation, color changes)
- Responsive design for various screen sizes

### Audio Capture:

- Handle browser microphone permissions gracefully
- Record audio at 16kHz (whisper.php requirement)
- **Continuous recording with automatic chunking**: One click starts, system auto-creates chunks, one click stops
- Use MediaRecorder API with timeslice for seamless chunking
- No recording gaps - chunks are created while recording continues

### Fetch API Implementation:

```javascript
// Continuous recording with auto-chunking example structure
mediaRecorder.start(3000); // 3-second timeslices
mediaRecorder.ondataavailable = async (event) => {
  if (event.data.size > 0) {
    const formData = new FormData();
    formData.append("audio", event.data);

    const response = await fetch("transcribe.php", {
      method: "POST",
      body: formData,
    });
    const result = await response.json();
    // Display transcription while recording continues
  }
};
```

## Backend Requirements

### PHP Endpoint:

- Accept audio chunk uploads via POST
- Use whisper.php's `readAudio()` for automatic format conversion
- Process each 2-5 second chunk individually
- Return JSON with transcription text for that chunk
- Proper error handling for model loading and transcription failures

### File Structure:

```
project/
├── composer.json (whisper.php dependency)
├── index.html (frontend)
├── transcribe.php (backend endpoint for chunks)
├── models/ (auto-created by ModelLoader)
└── temp_audio/ (temporary chunk storage)
```

## Error Handling

- FFI extension not enabled
- Model download failures (auto-handled by ModelLoader)
- Microphone permission denied
- Audio format conversion issues
- Transcription processing errors
- Network failures with fetch requests
- Handle cases where chunks produce no transcription

## Performance Considerations

- **Chunk size optimization**: 2-5 seconds balances responsiveness vs accuracy
- **Threading**: Use `->withNThreads(4)` (adjust based on server specs)
- **Memory management**: Clean up temporary audio files after processing
- **Network efficiency**: Minimize payload size for each chunk
- **Concurrent processing**: Handle multiple chunks if needed

## IMPORTANT: Ask Before Implementation

**Clarifying questions about:**

- Whether to store transcription history or keep in memory
- Export format priorities
- Threading configuration for your server specs
- Temporary file cleanup strategy
- Concurrent user handling requirements

## Technical Notes

- **Fetch API is required** - no XMLHttpRequest/jQuery AJAX
- **2-5 second chunking is mandatory** for near real-time experience
- whisper.php runs **only on PHP backend**, not in browser
- Each chunk is processed **independently** for immediate results
- Audio format conversion handled automatically by `readAudio()`
