<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Codewithkyrian\Whisper\Whisper;
use Codewithkyrian\Whisper\WhisperFullParams;
use Codewithkyrian\Whisper\ModelLoader;

use function Codewithkyrian\Whisper\readAudio;

/**
 * Real-time Speech Transcription Endpoint
 * 
 * Processes audio chunks and returns JSON transcription results
 */
class TranscriptionEndpoint
{
    private const MODEL_NAME = 'small.en';
    private const MAX_FILE_SIZE = 10 * 1024 * 1024; // 10MB
    private const ALLOWED_MIME_TYPES = [
        'audio/webm',
        'video/webm',  // Some browsers report WebM audio as video/webm
        'application/octet-stream',  // Generic binary type, often used for audio
        'audio/wav',
        'audio/ogg',
        'audio/mp4',
        'audio/mpeg'
    ];

    private string $modelsDir;
    private string $tempAudioDir;
    private string $sessionsDir;
    private ?Whisper $whisper = null;

    public function __construct()
    {
        $this->modelsDir = __DIR__ . '/models';
        $this->tempAudioDir = __DIR__ . '/temp_audio';
        $this->sessionsDir = __DIR__ . '/sessions';

        $this->ensureDirectoriesExist();
        $this->initializeWhisper();

        // Probabilistic cleanup of old temp files (10% chance)
        if (random_int(1, 10) === 1) {
            $this->cleanupOldTempFiles();
        }
    }

    public function handleRequest(): void
    {
        $audioFile = null;

        try {
            $this->setCorsHeaders();

            if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
                $this->sendResponse(['success' => true]);
                return;
            }

            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new InvalidArgumentException('Only POST requests are allowed');
            }

            // Check if we have the whisper instance ready
            if ($this->whisper === null) {
                throw new RuntimeException('Transcription service is not initialized. Please try again.');
            }

            // Check if this is PCM data or file upload
            if (isset($_POST['dataType']) && $_POST['dataType'] === 'pcm') {
                // Handle raw PCM data from Web Audio API
                $audioData = $_POST['audioData'] ?? '';
                $chunkId = $_POST['chunkId'] ?? 'unknown';
                $sessionId = $_POST['sessionId'] ?? 'default';
                $sampleRate = (int)($_POST['sampleRate'] ?? 16000);

                $transcription = $this->processPCMData($audioData, $chunkId, $sessionId, $sampleRate);
            } else {
                // Handle file upload (legacy MediaRecorder approach)
                $audioFile = $this->validateAndProcessUpload();
                $chunkId = $_POST['chunkId'] ?? 'unknown';
                $sessionId = $_POST['sessionId'] ?? 'default';

                $transcription = $this->processChunkWithSession($audioFile, $chunkId, $sessionId);
            }

            // Only cleanup if we have an audio file
            if (isset($audioFile)) {
                $this->cleanupTempFile($audioFile);
            }

            $this->sendResponse([
                'success' => true,
                'transcription' => $transcription,
                'chunkId' => $_POST['chunkId'] ?? null
            ]);
        } catch (InvalidArgumentException $e) {
            error_log("Validation error: " . $e->getMessage());

            if ($audioFile) {
                $this->cleanupTempFile($audioFile);
            }

            $this->sendResponse([
                'success' => false,
                'error' => $e->getMessage(),
                'type' => 'validation_error'
            ], 400);
        } catch (RuntimeException $e) {
            error_log("Runtime error: " . $e->getMessage());

            if ($audioFile) {
                $this->cleanupTempFile($audioFile);
            }

            $this->sendResponse([
                'success' => false,
                'error' => $e->getMessage(),
                'type' => 'runtime_error'
            ], 500);
        } catch (Exception $e) {
            error_log("Unexpected error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());

            if ($audioFile) {
                $this->cleanupTempFile($audioFile);
            }

            $this->sendResponse([
                'success' => false,
                'error' => 'An unexpected error occurred. Please try again.',
                'type' => 'unexpected_error'
            ], 500);
        }
    }

    private function setCorsHeaders(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        header('Content-Type: application/json');
    }

    private function ensureDirectoriesExist(): void
    {
        if (!is_dir($this->modelsDir)) {
            mkdir($this->modelsDir, 0755, true);
        }

        if (!is_dir($this->tempAudioDir)) {
            mkdir($this->tempAudioDir, 0755, true);
        }

        if (!is_dir($this->sessionsDir)) {
            mkdir($this->sessionsDir, 0755, true);
        }
    }

    private function initializeWhisper(): void
    {
        try {
            // Auto-download model if needed
            $modelPath = ModelLoader::loadModel(self::MODEL_NAME, $this->modelsDir);

            // Configure transcription parameters
            $params = WhisperFullParams::default()
                ->withNThreads(4)
                ->withLanguage('en')
                ->withPrintProgress(false)
                ->withPrintTimestamps(false);

            // Initialize Whisper with the model
            $this->whisper = Whisper::fromPretrained(
                self::MODEL_NAME,
                baseDir: $this->modelsDir,
                params: $params
            );
        } catch (Exception $e) {
            throw new RuntimeException("Failed to initialize Whisper: " . $e->getMessage());
        }
    }

    private function validateAndProcessUpload(): string
    {
        if (!isset($_FILES['audio'])) {
            throw new InvalidArgumentException('No audio file uploaded');
        }

        $uploadedFile = $_FILES['audio'];

        if ($uploadedFile['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('File upload error: ' . $this->getUploadErrorMessage($uploadedFile['error']));
        }

        if ($uploadedFile['size'] > self::MAX_FILE_SIZE) {
            throw new InvalidArgumentException('File size exceeds maximum allowed size');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $uploadedFile['tmp_name']);
        finfo_close($finfo);

        // Check if MIME type is allowed
        if (!in_array($mimeType, self::ALLOWED_MIME_TYPES)) {
            // For generic MIME types, also check file extension as fallback
            if ($mimeType === 'application/octet-stream') {
                $extension = strtolower($this->getFileExtension($uploadedFile['name']));
                $allowedExtensions = ['webm', 'wav', 'ogg', 'mp4', 'mp3', 'm4a'];

                if (!in_array($extension, $allowedExtensions)) {
                    throw new InvalidArgumentException("Unsupported file type: {$mimeType} with extension: {$extension}");
                }
                // If extension is valid, continue processing
            } else {
                throw new InvalidArgumentException("Unsupported file type: {$mimeType}");
            }
        }

        // Generate unique filename
        $chunkId = $_POST['chunkId'] ?? uniqid();
        $extension = $this->getFileExtension($uploadedFile['name']);
        $tempFilename = "chunk_{$chunkId}_{$extension}";
        $tempFilePath = $this->tempAudioDir . '/' . $tempFilename;

        if (!move_uploaded_file($uploadedFile['tmp_name'], $tempFilePath)) {
            throw new RuntimeException('Failed to save uploaded file');
        }

        return $tempFilePath;
    }

    private function transcribeAudio(string $audioFilePath): string
    {
        if ($this->whisper === null) {
            throw new RuntimeException('Whisper not initialized');
        }

        if (!file_exists($audioFilePath)) {
            throw new InvalidArgumentException('Audio file not found');
        }

        if (filesize($audioFilePath) === 0) {
            return ''; // Return empty string for empty files
        }

        try {
            // Read audio using whisper.php helper function
            $pcm = readAudio($audioFilePath);

            if (empty($pcm)) {
                return ''; // Return empty string for silent chunks
            }

            // Validate PCM data
            if (!is_array($pcm)) {
                throw new RuntimeException('Invalid audio data format');
            }

            // Transcribe the audio
            $segments = $this->whisper->transcribe($pcm);

            if (!is_array($segments) && !is_iterable($segments)) {
                throw new RuntimeException('Invalid transcription result format');
            }

            // Combine all segment texts
            $transcription = '';
            foreach ($segments as $segment) {
                if (!isset($segment->text)) {
                    continue; // Skip invalid segments
                }

                $text = trim($segment->text);
                if (!empty($text)) {
                    $transcription .= $text . ' ';
                }
            }

            return trim($transcription);
        } catch (RuntimeException $e) {
            // Re-throw runtime exceptions as-is
            throw $e;
        } catch (Exception $e) {
            $errorMsg = $e->getMessage();

            // Provide more specific error messages for common issues
            if (strpos($errorMsg, 'model') !== false) {
                throw new RuntimeException("Model loading error: Please try again or contact support");
            }

            if (strpos($errorMsg, 'memory') !== false) {
                throw new RuntimeException("Insufficient memory for transcription");
            }

            if (strpos($errorMsg, 'audio') !== false || strpos($errorMsg, 'format') !== false) {
                throw new InvalidArgumentException("Audio format not supported or corrupted");
            }

            throw new RuntimeException("Transcription failed: " . $errorMsg);
        }
    }

    private function hasValidOggHeader(string $filePath): bool
    {
        if (!file_exists($filePath) || filesize($filePath) < 32) {
            return false;
        }

        $handle = fopen($filePath, 'rb');
        if (!$handle) {
            return false;
        }

        $header = fread($handle, 64); // Read more bytes to catch OpusHead
        fclose($handle);

        // Check for OggS signature and look for OpusHead (indicates a header chunk)
        $isOgg = substr($header, 0, 4) === 'OggS';
        $hasOpusHead = strpos($header, 'OpusHead') !== false;

        // Debug the header detection
        $debugLog = "debug.log";
        $timestamp = date('Y-m-d H:i:s');
        $headerHex = bin2hex(substr($header, 0, 32));
        file_put_contents($debugLog, "[{$timestamp}] Header analysis for {$filePath}:\n", FILE_APPEND | LOCK_EX);
        file_put_contents($debugLog, "[{$timestamp}]   isOgg: " . ($isOgg ? 'YES' : 'NO') . "\n", FILE_APPEND | LOCK_EX);
        file_put_contents($debugLog, "[{$timestamp}]   hasOpusHead: " . ($hasOpusHead ? 'YES' : 'NO') . "\n", FILE_APPEND | LOCK_EX);
        file_put_contents($debugLog, "[{$timestamp}]   Header hex: {$headerHex}\n", FILE_APPEND | LOCK_EX);

        return $isOgg && $hasOpusHead;
    }

    private function processChunkWithSession(string $audioFile, string $chunkId, string $sessionId): string
    {
        $debugLog = "debug.log";
        $timestamp = date('Y-m-d H:i:s');

        // Create session directory if it doesn't exist
        $sessionDir = $this->sessionsDir . '/' . $sessionId;
        if (!is_dir($sessionDir)) {
            mkdir($sessionDir, 0755, true);
        }

        // Copy chunk to session directory
        $sessionChunkFile = $sessionDir . '/chunk_' . $chunkId . '.ogg';
        copy($audioFile, $sessionChunkFile);

        file_put_contents($debugLog, "[{$timestamp}] Session {$sessionId} - Added chunk {$chunkId}\n", FILE_APPEND | LOCK_EX);

        // Check if this chunk has a valid header (first chunk or new segment)
        $hasValidHeader = $this->hasValidOggHeader($audioFile);

        // Use proper streaming approach - accumulate chunks and process with callbacks
        file_put_contents($debugLog, "[{$timestamp}] Adding chunk {$chunkId} to session buffer\n", FILE_APPEND | LOCK_EX);

        // Smart processing: Only process header chunks individually
        // Continuation chunks are stored but not processed (they're malformed)
        $chunkNum = (int)$chunkId;

        if ($hasValidHeader) {
            // This is a complete chunk - process it directly
            file_put_contents($debugLog, "[{$timestamp}] Processing header chunk {$chunkId} directly\n", FILE_APPEND | LOCK_EX);

            try {
                $transcription = $this->transcribeAudio($audioFile);

                if (!empty($transcription)) {
                    file_put_contents($debugLog, "[{$timestamp}] Header chunk transcription: '" . $transcription . "'\n", FILE_APPEND | LOCK_EX);
                    return $transcription;
                }
            } catch (Exception $e) {
                file_put_contents($debugLog, "[{$timestamp}] Header chunk failed: " . $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
            }
        } else {
            // This is a continuation chunk - just store it
            file_put_contents($debugLog, "[{$timestamp}] Storing continuation chunk {$chunkId} (cannot process alone)\n", FILE_APPEND | LOCK_EX);
        }

        return ''; // Return empty for continuation chunks
    }

    private function processPCMData(string $audioDataJson, string $chunkId, string $sessionId, int $sampleRate): string
    {
        $debugLog = "debug.log";
        $timestamp = date('Y-m-d H:i:s');

        try {
            file_put_contents($debugLog, "[{$timestamp}] Processing PCM chunk {$chunkId} for session {$sessionId} at {$sampleRate}Hz\n", FILE_APPEND | LOCK_EX);

            // Decode JSON array of PCM samples
            $pcmArray = json_decode($audioDataJson, true);
            if (!is_array($pcmArray)) {
                throw new InvalidArgumentException("Invalid PCM data format");
            }

            file_put_contents($debugLog, "[{$timestamp}] Decoded " . count($pcmArray) . " PCM samples\n", FILE_APPEND | LOCK_EX);

            // Convert to float array if needed
            $pcmData = array_map('floatval', $pcmArray);

            if (empty($pcmData)) {
                file_put_contents($debugLog, "[{$timestamp}] Empty PCM data, skipping\n", FILE_APPEND | LOCK_EX);
                return '';
            }

            // Create temporary WAV file to leverage readAudio() for automatic resampling
            $tempWavFile = $this->createTempWavFile($pcmData, $sampleRate, $chunkId);

            // Use readAudio() which handles resampling to 16kHz automatically
            $resampledPcm = readAudio($tempWavFile);

            // Clean up temp file
            unlink($tempWavFile);

            if (empty($resampledPcm)) {
                file_put_contents($debugLog, "[{$timestamp}] Empty resampled PCM data, skipping\n", FILE_APPEND | LOCK_EX);
                return '';
            }

            // Use whisper.php to transcribe the resampled PCM data
            $segments = $this->whisper->transcribe($resampledPcm, 4);

            // Extract text from segments
            $transcriptionTexts = [];
            foreach ($segments as $segment) {
                $text = $segment->text ?? '';
                if (!empty(trim($text))) {
                    $transcriptionTexts[] = trim($text);
                }
            }

            $finalTranscription = implode(' ', $transcriptionTexts);

            file_put_contents($debugLog, "[{$timestamp}] PCM transcription result: '{$finalTranscription}'\n", FILE_APPEND | LOCK_EX);

            return $finalTranscription;
        } catch (Exception $e) {
            file_put_contents($debugLog, "[{$timestamp}] PCM processing error: " . $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
            throw $e;
        }
    }

    private function createTempWavFile(array $pcmData, int $sampleRate, string $chunkId): string
    {
        $tempWavFile = $this->tempAudioDir . "/pcm_chunk_{$chunkId}_" . time() . ".wav";

        // WAV file parameters
        $numChannels = 1; // Mono
        $bitsPerSample = 32; // 32-bit float
        $bytesPerSample = $bitsPerSample / 8;
        $blockAlign = $numChannels * $bytesPerSample;
        $numSamples = count($pcmData);
        $dataSize = $numSamples * $bytesPerSample;
        $fileSize = 36 + $dataSize;

        // Create WAV header
        $header = pack(
            'A4VA4A4VvvVVvvA4V',
            'RIFF',             // ChunkID
            $fileSize,          // ChunkSize
            'WAVE',             // Format
            'fmt ',             // Subchunk1ID
            16,                 // Subchunk1Size (PCM)
            3,                  // AudioFormat (IEEE float)
            $numChannels,       // NumChannels
            $sampleRate,        // SampleRate
            $sampleRate * $blockAlign, // ByteRate
            $blockAlign,        // BlockAlign
            $bitsPerSample,     // BitsPerSample
            'data',             // Subchunk2ID
            $dataSize           // Subchunk2Size
        );

        // Convert PCM float data to bytes (little-endian IEEE 754)
        $audioData = '';
        foreach ($pcmData as $sample) {
            $audioData .= pack('f', $sample);
        }

        // Write WAV file
        file_put_contents($tempWavFile, $header . $audioData);

        return $tempWavFile;
    }

    private function concatenateSessionChunks(string $sessionDir, string $currentChunkId): ?string
    {
        // Find all chunks up to and including the current chunk
        $chunks = [];
        for ($i = 1; $i <= (int)$currentChunkId; $i++) {
            $chunkFile = $sessionDir . '/chunk_' . $i . '.ogg';
            if (file_exists($chunkFile)) {
                $chunks[] = $chunkFile;
            }
        }

        if (empty($chunks)) {
            return null;
        }

        // If only one chunk, return it directly
        if (count($chunks) === 1) {
            return $chunks[0];
        }

        // Create concatenated file using simple binary concatenation
        // Note: This is a simple approach - for production, you'd want proper OGG concatenation
        $concatenatedFile = $sessionDir . '/combined_' . $currentChunkId . '.ogg';
        $outputHandle = fopen($concatenatedFile, 'wb');

        foreach ($chunks as $chunkFile) {
            $inputHandle = fopen($chunkFile, 'rb');
            stream_copy_to_stream($inputHandle, $outputHandle);
            fclose($inputHandle);
        }

        fclose($outputHandle);
        return $concatenatedFile;
    }

    private function createSessionAudioFile(string $sessionDir, string $currentChunkId): ?string
    {
        // This creates a complete audio file by taking only the first chunk (with header)
        // In a real streaming solution, you'd need proper OGG concatenation tools

        // Find the first chunk (which has the header)
        $firstChunk = $sessionDir . '/chunk_1.ogg';
        if (!file_exists($firstChunk)) {
            return null;
        }

        // For now, return the first chunk as it's the only complete one
        // TODO: Implement proper OGG streaming concatenation
        $sessionAudioFile = $sessionDir . '/session_' . $currentChunkId . '.ogg';
        copy($firstChunk, $sessionAudioFile);

        return $sessionAudioFile;
    }

    private function createStreamingAudioFile(string $sessionDir, string $currentChunkId): ?string
    {
        // For streaming, use the first chunk which has complete headers
        $firstChunk = $sessionDir . '/chunk_1.ogg';
        if (!file_exists($firstChunk)) {
            return null;
        }

        $streamingFile = $sessionDir . '/streaming_' . $currentChunkId . '.ogg';
        copy($firstChunk, $streamingFile);

        return $streamingFile;
    }

    private function transcribeAudioWithStreaming(string $audioFile, string $debugLog, string $timestamp): string
    {
        try {
            file_put_contents($debugLog, "[{$timestamp}] Starting streaming transcription\n", FILE_APPEND | LOCK_EX);

            // Read the audio data
            $pcm = readAudio($audioFile);

            if (empty($pcm)) {
                return '';
            }

            // Use simple transcription without callbacks for now to avoid API issues
            $segments = $this->whisper->transcribe($pcm, 4); // Simple call with thread count

            // Extract text from segments
            $segmentTexts = [];
            foreach ($segments as $segment) {
                $text = $segment->text ?? '';
                if (!empty(trim($text))) {
                    $segmentTexts[] = trim($text);
                    file_put_contents($debugLog, "[{$timestamp}] Segment: '" . trim($text) . "'\n", FILE_APPEND | LOCK_EX);
                }
            }

            $finalTranscription = implode(' ', $segmentTexts);

            file_put_contents($debugLog, "[{$timestamp}] Final streaming result: '" . $finalTranscription . "'\n", FILE_APPEND | LOCK_EX);

            return $finalTranscription;
        } catch (Exception $e) {
            file_put_contents($debugLog, "[{$timestamp}] Streaming transcription error: " . $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
            return '';
        }
    }

    private function cleanupTempFile(string $filePath): void
    {
        // Keep files for debugging - don't delete them
        $debugLog = "debug.log";
        $timestamp = date('Y-m-d H:i:s');
        file_put_contents($debugLog, "[{$timestamp}] Keeping file for analysis: {$filePath}\n", FILE_APPEND | LOCK_EX);

        // TODO: Re-enable cleanup after debugging
        // if (file_exists($filePath)) {
        //     if (!unlink($filePath)) {
        //         error_log("Failed to delete temporary file: {$filePath}");
        //     }
        // }
    }

    private function cleanupOldTempFiles(): void
    {
        try {
            $maxAge = 3600; // 1 hour in seconds
            $currentTime = time();

            if (!is_dir($this->tempAudioDir)) {
                return;
            }

            $files = scandir($this->tempAudioDir);

            if ($files === false) {
                error_log("Failed to scan temp audio directory: {$this->tempAudioDir}");
                return;
            }

            foreach ($files as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }

                $filePath = $this->tempAudioDir . '/' . $file;

                if (!is_file($filePath)) {
                    continue;
                }

                $fileAge = $currentTime - filemtime($filePath);

                if ($fileAge > $maxAge) {
                    if (!unlink($filePath)) {
                        error_log("Failed to delete old temp file: {$filePath}");
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Error during temp file cleanup: " . $e->getMessage());
        }
    }

    private function getUploadErrorMessage(int $errorCode): string
    {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize directive',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE directive',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
            UPLOAD_ERR_EXTENSION => 'File upload stopped by extension',
        ];

        return $messages[$errorCode] ?? 'Unknown upload error';
    }

    private function getFileExtension(string $filename): string
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        return $extension ?: 'webm';
    }

    private function sendResponse(array $data, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
}

// Handle the request
try {
    $endpoint = new TranscriptionEndpoint();
    $endpoint->handleRequest();
} catch (Exception $e) {
    error_log("Fatal transcription error: " . $e->getMessage());

    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Internal server error'
    ]);
}
