// Real-time Speech Transcription App
class TranscriptionApp {
  constructor() {
    this.mediaRecorder = null;
    this.audioChunks = [];
    this.allTranscriptions = [];
    this.isRecording = false;
    this.chunkIndex = 0;
    this.sessionId = null;
    this.typingTimeout = null;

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

    // Check for Web Audio API (primary method)
    if (!window.AudioContext && !window.webkitAudioContext) {
      errors.push(
        "Web Audio API is not supported in your browser. Please update to a newer version."
      );
    }

    // Check for MediaRecorder API (legacy fallback)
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
          channelCount: 1, // Mono
          echoCancellation: false,
          noiseSuppression: false,
          autoGainControl: false,
        },
      });

      // Generate a unique session ID for this recording session
      this.sessionId =
        "session_" + Date.now() + "_" + Math.random().toString(36).substr(2, 9);
      this.chunkIndex = 0; // Reset chunk counter

      await this.setupWebAudioAPI(stream);

      this.isRecording = true;
      this.updateUI("recording");
      this.clearTranscription();
    } catch (error) {
      this.showError(`Microphone access denied: ${error.message}`);
    }
  }

  async setupWebAudioAPI(stream) {
    try {
      // Create audio context with default sample rate (browser will choose optimal rate)
      // The backend's readAudio() will handle resampling to 16kHz automatically
      this.audioContext = new (window.AudioContext ||
        window.webkitAudioContext)();

      // Create source from microphone stream
      this.sourceNode = this.audioContext.createMediaStreamSource(stream);

      // Try to use modern AudioWorklet, fallback to deprecated ScriptProcessor
      if (this.audioContext.audioWorklet) {
        await this.setupAudioWorklet();
      } else {
        this.setupScriptProcessor();
      }

      // Connect the audio processing chain
      this.sourceNode.connect(this.processorNode);
      // Note: Not connecting to destination to avoid feedback

      this.stream = stream; // Keep reference for cleanup

      const processorType = this.audioContext.audioWorklet
        ? "AudioWorklet"
        : "ScriptProcessor";
      console.log(
        `Web Audio API setup complete - using ${processorType} with raw PCM data`
      );
    } catch (error) {
      throw new Error(`Web Audio API setup failed: ${error.message}`);
    }
  }

  async setupAudioWorklet() {
    try {
      // Load the AudioWorklet processor module
      await this.audioContext.audioWorklet.addModule("audio-processor.js");

      // Create the AudioWorklet node
      this.processorNode = new AudioWorkletNode(
        this.audioContext,
        "audio-chunk-processor"
      );

      // Listen for messages from the worklet
      this.processorNode.port.onmessage = (event) => {
        if (event.data.type === "audioChunk" && this.isRecording) {
          this.processAudioPCMChunk(event.data.data, event.data.sampleRate);
        } else if (event.data.type === "info") {
          console.log(
            `AudioWorklet: Using native sample rate ${event.data.sampleRate}Hz, ${event.data.samplesPerChunk} samples per chunk`
          );
        }
      };

      console.log("Using modern AudioWorklet for audio processing");
    } catch (error) {
      console.warn(
        "AudioWorklet failed, falling back to ScriptProcessor:",
        error
      );
      this.setupScriptProcessor();
    }
  }

  setupScriptProcessor() {
    // Fallback to deprecated ScriptProcessor for better browser compatibility
    this.processorNode = this.audioContext.createScriptProcessor(4096, 1, 1);

    // Audio buffer for accumulating samples
    this.audioBuffer = [];
    this.CHUNK_DURATION = 3; // seconds
    this.actualSampleRate = this.audioContext.sampleRate;
    this.samplesPerChunk = this.CHUNK_DURATION * this.actualSampleRate;

    console.log(
      `ScriptProcessor: Using native sample rate ${this.actualSampleRate}Hz, ${this.samplesPerChunk} samples per chunk`
    );

    // Process audio data in real-time
    this.processorNode.onaudioprocess = (audioProcessingEvent) => {
      if (!this.isRecording) return;

      const inputData = audioProcessingEvent.inputBuffer.getChannelData(0);

      // Accumulate audio samples at native sample rate
      this.audioBuffer.push(...inputData);

      // When we have enough samples for a chunk, process it
      if (this.audioBuffer.length >= this.samplesPerChunk) {
        const chunk = this.audioBuffer.splice(0, this.samplesPerChunk);
        this.processAudioPCMChunk(chunk, this.actualSampleRate);
      }
    };

    console.log(
      "Using legacy ScriptProcessor for audio processing (AudioWorklet not available)"
    );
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

  async processAudioPCMChunk(pcmData, sampleRate = 16000) {
    const chunkId = ++this.chunkIndex;

    try {
      console.log(
        `Processing PCM chunk ${chunkId} with ${pcmData.length} samples`
      );

      const formData = new FormData();

      // Convert Float32Array to JSON string for transmission
      const pcmArray = Array.from(pcmData);
      const audioData = JSON.stringify(pcmArray);

      formData.append("audioData", audioData);
      formData.append("chunkId", chunkId);
      formData.append("sessionId", this.sessionId);
      formData.append("sampleRate", sampleRate);
      formData.append("dataType", "pcm");

      // Add timeout for fetch request
      const controller = new AbortController();
      const timeoutId = setTimeout(() => controller.abort(), 30000);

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
        } catch (parseError) {
          // If JSON parsing fails, use the default error message
        }
        throw new Error(errorMessage);
      }

      const result = await response.json();

      if (result.success && result.transcription) {
        this.appendTranscription(result.transcription);
        this.updateStatus(
          `Chunk ${chunkId} processed • ${result.transcription.slice(0, 30)}...`
        );
      } else if (result.error) {
        throw new Error(result.error);
      }
    } catch (error) {
      console.error(`Error processing PCM chunk ${chunkId}:`, error);

      if (error.name === "AbortError") {
        this.updateStatus(
          `Request timeout for chunk ${chunkId}. Please check your connection.`
        );
      } else if (error.message.includes("NetworkError")) {
        this.updateStatus(
          `Network error for chunk ${chunkId}. Please check your connection.`
        );
      } else {
        this.updateStatus(`Error: ${error.message}`);
      }
    }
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
      formData.append("sessionId", this.sessionId);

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
    if (this.isRecording) {
      this.isRecording = false;

      // Clean up Web Audio API resources
      if (this.processorNode) {
        this.sourceNode.disconnect();
        this.processorNode.disconnect();

        // Send reset command to AudioWorklet if applicable
        if (this.processorNode.port) {
          this.processorNode.port.postMessage({ command: "reset" });
        }

        this.processorNode = null;
        this.sourceNode = null;
      }

      // Clean up MediaRecorder (legacy support)
      if (this.mediaRecorder) {
        this.mediaRecorder.stop();
      }

      // Stop microphone stream
      if (this.stream) {
        this.stream.getTracks().forEach((track) => track.stop());
      }

      // Suspend audio context to free resources
      if (this.audioContext) {
        this.audioContext.suspend();
      }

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
    // Cancel any ongoing typing animation
    if (this.typingTimeout) {
      clearTimeout(this.typingTimeout);
      this.typingTimeout = null;
    }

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

    // Get the existing text and new text
    const existingText = this.allTranscriptions
      .slice(0, -1)
      .map((t) => t.text)
      .join(" ");
    const newText = text.trim();

    // Start typing animation for the new text
    this.typeNewText(existingText, newText);
  }

  async typeNewText(existingText, newText) {
    // Cancel any existing typing animation
    if (this.typingTimeout) {
      clearTimeout(this.typingTimeout);
    }

    const baseText = existingText ? existingText + " " : "";
    const fullNewText = newText;

    // Add a subtle typing cursor
    const cursor = '<span class="typing-cursor">|</span>';

    // Set the base text immediately
    this.transcriptionArea.innerHTML = baseText;

    // Type character by character for classic typewriter effect
    for (let i = 0; i <= fullNewText.length; i++) {
      await new Promise((resolve) => {
        this.typingTimeout = setTimeout(() => {
          const partialNewText = fullNewText.substring(0, i);
          const showCursor = i < fullNewText.length;

          this.transcriptionArea.innerHTML =
            baseText + partialNewText + (showCursor ? cursor : "");

          // Auto-scroll to bottom during typing
          this.transcriptionArea.scrollTop =
            this.transcriptionArea.scrollHeight;

          resolve();
        }, 25); // 25ms per character for faster typing effect
      });
    }

    // Remove cursor and set final text content
    this.transcriptionArea.innerHTML = baseText + fullNewText;

    // Final scroll to bottom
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
