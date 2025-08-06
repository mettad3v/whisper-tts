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
    private ?Whisper $whisper = null;

    public function __construct()
    {
        $this->modelsDir = __DIR__ . '/models';
        $this->tempAudioDir = __DIR__ . '/temp_audio';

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

            $audioFile = $this->validateAndProcessUpload();
            $chunkId = $_POST['chunkId'] ?? 'unknown';

            // For now, only process chunks with proper headers (chunk 1)
            // This avoids the "malformed" error with continuation chunks
            if ($chunkId === '1') {
                $transcription = $this->transcribeAudio($audioFile);
            } else {
                // Skip continuation chunks for now - they don't have headers
                $transcription = '';
            }

            $this->cleanupTempFile($audioFile);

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

    private function cleanupTempFile(string $filePath): void
    {
        if (file_exists($filePath)) {
            if (!unlink($filePath)) {
                error_log("Failed to delete temporary file: {$filePath}");
            }
        }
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
