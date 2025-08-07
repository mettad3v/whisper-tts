/**
 * AudioWorklet processor for real-time audio chunking
 * Replaces the deprecated ScriptProcessor for better performance
 */
class AudioChunkProcessor extends AudioWorkletProcessor {
  constructor() {
    super();

    // Configuration
    this.CHUNK_DURATION = 3; // seconds
    this.samplesPerChunk = null; // Will be calculated based on actual sample rate

    // Audio buffer for accumulating samples
    this.audioBuffer = [];
    this.chunkIndex = 0;
    this.actualSampleRate = null;

    // Listen for messages from main thread
    this.port.onmessage = (event) => {
      if (event.data.command === "reset") {
        this.audioBuffer = [];
        this.chunkIndex = 0;
      }
    };
  }

  process(inputs, outputs, parameters) {
    const input = inputs[0];

    // Initialize sample rate on first call
    if (this.actualSampleRate === null) {
      this.actualSampleRate = sampleRate; // Global sampleRate from AudioWorklet context
      this.samplesPerChunk = this.CHUNK_DURATION * this.actualSampleRate;
      
      // Send info to main thread
      this.port.postMessage({
        type: "info",
        sampleRate: this.actualSampleRate,
        samplesPerChunk: this.samplesPerChunk
      });
    }

    // Check if we have valid input
    if (input && input.length > 0) {
      const inputChannel = input[0]; // Get first channel (mono)

      if (inputChannel && inputChannel.length > 0) {
        // Accumulate audio samples at native sample rate
        this.audioBuffer.push(...inputChannel);

        // When we have enough samples for a chunk, send it to main thread
        while (this.audioBuffer.length >= this.samplesPerChunk) {
          const chunk = this.audioBuffer.splice(0, this.samplesPerChunk);
          this.chunkIndex++;

          // Send chunk to main thread for processing
          this.port.postMessage({
            type: "audioChunk",
            data: chunk,
            chunkId: this.chunkIndex,
            sampleCount: chunk.length,
            sampleRate: this.actualSampleRate
          });
        }
      }
    }

    // Keep the processor alive
    return true;
  }
}

// Register the processor
registerProcessor("audio-chunk-processor", AudioChunkProcessor);
