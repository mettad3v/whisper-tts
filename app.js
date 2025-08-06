// Real-time Speech Transcription App
class TranscriptionApp {
  constructor() {
    this.mediaRecorder = null;
    this.audioChunks = [];
    this.allTranscriptions = [];
    this.isRecording = false;
    this.chunkIndex = 0;

    this.micButton = document.getElementById("micButton");
    this.status = document.getElementById("status");
    this.transcriptionArea = document.getElementById("transcriptionArea");
    this.exportBtn = document.getElementById("exportBtn");
    this.errorMessage = document.getElementById("errorMessage");

    this.initializeEventListeners();
    this.checkBrowserSupport();
  }

  initializeEventListeners() {
    this.micButton.addEventListener("click", () => this.toggleRecording());
    this.exportBtn.addEventListener("click", () => this.exportTranscription());
  }

  checkBrowserSupport() {
    const errors = [];

    // Check for HTTPS (required for getUserMedia in most browsers)
    if (location.protocol !== "https:" && location.hostname !== "localhost") {
      errors.push(
        "Audio recording requires HTTPS. Please use a secure connection."
      );
    }

    // Check for MediaDevices API
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      errors.push(
        "Your browser does not support audio recording. Please use a modern browser (Chrome 53+, Firefox 36+, Safari 11+)."
      );
    }

    // Check for MediaRecorder API
    if (!window.MediaRecorder) {
      errors.push(
        "MediaRecorder is not supported in your browser. Please update to a newer version."
      );
    }

    // Check for Fetch API
    if (!window.fetch) {
      errors.push("Fetch API is not supported. Please update your browser.");
    }

    // Check for required audio codec support
    if (window.MediaRecorder) {
      const supportedTypes = [
        "audio/webm;codecs=opus",
        "audio/webm",
        "audio/wav",
      ];

      const hasSupport = supportedTypes.some((type) =>
        MediaRecorder.isTypeSupported(type)
      );

      if (!hasSupport) {
        errors.push(
          "No supported audio recording formats found in your browser."
        );
      }
    }

    // Check for Blob and URL support (for export)
    if (!window.Blob || !window.URL || !window.URL.createObjectURL) {
      errors.push(
        "File download functionality is not supported in your browser."
      );
    }

    if (errors.length > 0) {
      this.showError(errors.join(" "));
      return false;
    }

    return true;
  }

  async toggleRecording() {
    if (!this.isRecording) {
      await this.startRecording();
    } else {
      this.stopRecording();
    }
  }

  async startRecording() {
    try {
      const stream = await navigator.mediaDevices.getUserMedia({
        audio: {
          sampleRate: 16000, // Whisper.php requirement
          channelCount: 1,
          echoCancellation: true,
          noiseSuppression: true,
        },
      });

      this.setupMediaRecorder(stream);
      this.mediaRecorder.start(3000); // 3-second chunks

      this.isRecording = true;
      this.updateUI("recording");
      this.clearTranscription();
    } catch (error) {
      this.showError(`Microphone access denied: ${error.message}`);
    }
  }

  setupMediaRecorder(stream) {
    // Try different audio formats in order of preference
    const formats = [
      "audio/ogg;codecs=opus", // Supported by libsndfile AND browser
      "audio/ogg", // Fallback OGG without codec specification
      "audio/wav", // Most universally supported (but not by this browser)
      "audio/webm;codecs=opus", // Good compression, but not supported by libsndfile
      "audio/webm", // Fallback WebM
      "audio/mp4", // Alternative
    ];

    let selectedFormat = null;
    for (const format of formats) {
      if (MediaRecorder.isTypeSupported(format)) {
        selectedFormat = format;
        break;
      }
    }

    if (!selectedFormat) {
      throw new Error("No supported audio recording format found");
    }

    console.log(`Using audio format: ${selectedFormat}`);
    this.mediaRecorder = new MediaRecorder(stream, {
      mimeType: selectedFormat,
    });

    this.mediaRecorder.ondataavailable = async (event) => {
      if (event.data.size > 0 && this.isRecording) {
        await this.processAudioChunk(event.data);
      }
    };

    this.mediaRecorder.onstop = () => {
      stream.getTracks().forEach((track) => track.stop());
      this.updateUI("idle");
    };

    this.mediaRecorder.onerror = (error) => {
      this.showError(`Recording error: ${error.error}`);
      this.stopRecording();
    };
  }

  async processAudioChunk(audioBlob) {
    this.chunkIndex++;
    const chunkId = this.chunkIndex;

    try {
      this.updateStatus(`Processing chunk ${chunkId}...`);

      // Validate audio blob
      if (!audioBlob || audioBlob.size === 0) {
        console.warn(`Chunk ${chunkId} is empty, skipping...`);
        return;
      }

      // Check if blob is too large (client-side check)
      const maxSize = 10 * 1024 * 1024; // 10MB
      if (audioBlob.size > maxSize) {
        throw new Error(
          `Audio chunk ${chunkId} is too large (${Math.round(
            audioBlob.size / 1024 / 1024
          )}MB)`
        );
      }

      const formData = new FormData();

      // Determine file extension based on blob type
      let extension = "webm"; // default
      if (audioBlob.type.includes("wav")) {
        extension = "wav";
      } else if (audioBlob.type.includes("mp4")) {
        extension = "mp4";
      } else if (audioBlob.type.includes("ogg")) {
        extension = "ogg";
      }

      formData.append("audio", audioBlob, `chunk_${chunkId}.${extension}`);
      formData.append("chunkId", chunkId);

      // Add timeout for fetch request
      const controller = new AbortController();
      const timeoutId = setTimeout(() => controller.abort(), 30000); // 30 second timeout

      const response = await fetch("transcribe.php", {
        method: "POST",
        body: formData,
        signal: controller.signal,
      });

      clearTimeout(timeoutId);

      if (!response.ok) {
        let errorMessage = `Server error (${response.status})`;

        try {
          const errorData = await response.json();
          if (errorData.error) {
            errorMessage = errorData.error;
          }
        } catch (e) {
          // If response isn't JSON, use status text
          errorMessage = response.statusText || errorMessage;
        }

        throw new Error(errorMessage);
      }

      const result = await response.json();

      if (result.success) {
        if (result.transcription && result.transcription.trim()) {
          this.appendTranscription(result.transcription, chunkId);
        }
        // Silent chunks (no transcription) are handled gracefully
      } else {
        const errorMsg = result.error || "Unknown transcription error";
        console.warn(`Chunk ${chunkId} transcription failed:`, errorMsg);

        // Don't show error to user for individual chunk failures
        // unless it's a critical error
        if (errorMsg.includes("model") || errorMsg.includes("initialization")) {
          this.showError(`Transcription service error: ${errorMsg}`);
        }
      }
    } catch (error) {
      console.error(`Error processing chunk ${chunkId}:`, error);

      if (error.name === "AbortError") {
        this.showError(
          `Request timeout for chunk ${chunkId}. Please check your connection.`
        );
      } else if (error.message.includes("Failed to fetch")) {
        this.showError(
          "Network error. Please check your internet connection and server status."
        );
      } else if (error.message.includes("too large")) {
        this.showError(error.message);
      } else {
        this.showError(
          `Failed to process audio chunk ${chunkId}: ${error.message}`
        );
      }
    }

    if (this.isRecording) {
      this.updateStatus("Recording... Speak clearly into the microphone");
    }
  }

  stopRecording() {
    if (this.mediaRecorder && this.isRecording) {
      this.isRecording = false;
      this.mediaRecorder.stop();
      this.updateUI("processing");
      this.updateStatus("Finishing transcription...");

      // Enable export after a short delay to ensure all chunks are processed
      setTimeout(() => {
        this.updateUI("idle");
        this.updateStatus("Recording complete. Click to start a new session.");
        this.enableExport();
      }, 2000);
    }
  }

  updateUI(state) {
    this.micButton.className = `mic-button ${state}`;

    switch (state) {
      case "recording":
        this.micButton.innerHTML = "⏸️";
        this.updateStatus("Recording... Speak clearly into the microphone");
        break;
      case "processing":
        this.micButton.innerHTML = "⏳";
        this.updateStatus("Processing final chunks...");
        break;
      case "idle":
      default:
        this.micButton.innerHTML = "🎤";
        if (!this.allTranscriptions.length) {
          this.updateStatus("Click the microphone to start recording");
        }
        break;
    }
  }

  updateStatus(message) {
    this.status.textContent = message;
  }

  clearTranscription() {
    this.allTranscriptions = [];
    this.chunkIndex = 0;
    this.transcriptionArea.textContent =
      "Your transcription will appear here...";
    this.transcriptionArea.classList.add("empty");
    this.disableExport();
    this.hideError();
  }

  appendTranscription(text, chunkId) {
    if (!text || text.trim().length === 0) {
      return;
    }

    // Remove empty state
    if (this.transcriptionArea.classList.contains("empty")) {
      this.transcriptionArea.classList.remove("empty");
      this.transcriptionArea.textContent = "";
    }

    // Store transcription with metadata
    this.allTranscriptions.push({
      chunkId,
      text: text.trim(),
      timestamp: new Date().toISOString(),
    });

    // Update display
    const fullText = this.allTranscriptions.map((t) => t.text).join(" ");

    this.transcriptionArea.textContent = fullText;

    // Auto-scroll to bottom
    this.transcriptionArea.scrollTop = this.transcriptionArea.scrollHeight;
  }

  enableExport() {
    if (this.allTranscriptions.length > 0) {
      this.exportBtn.classList.add("enabled");
    }
  }

  disableExport() {
    this.exportBtn.classList.remove("enabled");
  }

  exportTranscription() {
    try {
      if (this.allTranscriptions.length === 0) {
        this.showError("No transcription to export");
        return;
      }

      const fullText = this.allTranscriptions.map((t) => t.text).join(" ");

      if (!fullText.trim()) {
        this.showError("No transcription content to export");
        return;
      }

      const timestamp = new Date()
        .toISOString()
        .slice(0, 19)
        .replace(/:/g, "-");
      const filename = `transcription_${timestamp}.txt`;

      // Create blob with UTF-8 encoding
      const blob = new Blob([fullText], {
        type: "text/plain;charset=utf-8",
      });

      // Check if browser supports download
      if (!window.URL || !window.URL.createObjectURL) {
        throw new Error("Your browser doesn't support file downloads");
      }

      const url = URL.createObjectURL(blob);

      const a = document.createElement("a");
      a.href = url;
      a.download = filename;
      a.style.display = "none";

      document.body.appendChild(a);

      // Trigger download
      a.click();

      // Cleanup with delay to ensure download starts
      setTimeout(() => {
        if (document.body.contains(a)) {
          document.body.removeChild(a);
        }
        URL.revokeObjectURL(url);
      }, 100);

      this.updateStatus(`Exported: ${filename}`);
    } catch (error) {
      console.error("Export error:", error);
      this.showError(`Failed to export transcription: ${error.message}`);
    }
  }

  showError(message) {
    this.errorMessage.textContent = message;
    this.errorMessage.style.display = "block";
    console.error("TranscriptionApp Error:", message);
  }

  hideError() {
    this.errorMessage.style.display = "none";
  }
}

// Initialize the app when DOM is loaded
document.addEventListener("DOMContentLoaded", () => {
  new TranscriptionApp();
});
