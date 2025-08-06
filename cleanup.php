<?php

declare(strict_types=1);

/**
 * Cleanup Utility for Whisper TTS Application
 * 
 * This script can be run via cron job or manually to clean up old temporary files
 * Usage: php cleanup.php [--max-age-hours=1] [--dry-run]
 */

class CleanupUtility
{
    private string $tempAudioDir;
    private int $maxAgeHours;
    private bool $dryRun;

    public function __construct(int $maxAgeHours = 1, bool $dryRun = false)
    {
        $this->tempAudioDir = __DIR__ . '/temp_audio';
        $this->maxAgeHours = $maxAgeHours;
        $this->dryRun = $dryRun;
    }

    public function run(): void
    {
        $this->log("Starting cleanup process...");
        $this->log("Max age: {$this->maxAgeHours} hours");
        $this->log("Dry run: " . ($this->dryRun ? 'YES' : 'NO'));
        $this->log("Directory: {$this->tempAudioDir}");

        if (!is_dir($this->tempAudioDir)) {
            $this->log("Temp directory does not exist: {$this->tempAudioDir}");
            return;
        }

        $this->cleanupTempFiles();
        $this->log("Cleanup process completed.");
    }

    private function cleanupTempFiles(): void
    {
        $maxAgeSeconds = $this->maxAgeHours * 3600;
        $currentTime = time();
        $deletedCount = 0;
        $totalSize = 0;

        $files = scandir($this->tempAudioDir);

        if ($files === false) {
            $this->log("ERROR: Failed to scan directory: {$this->tempAudioDir}");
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
            $fileSize = filesize($filePath);

            if ($fileAge > $maxAgeSeconds) {
                $this->log("Found old file: {$file} (age: " . round($fileAge / 3600, 2) . " hours, size: {$fileSize} bytes)");

                if (!$this->dryRun) {
                    if (unlink($filePath)) {
                        $deletedCount++;
                        $totalSize += $fileSize;
                        $this->log("Deleted: {$file}");
                    } else {
                        $this->log("ERROR: Failed to delete: {$file}");
                    }
                } else {
                    $deletedCount++;
                    $totalSize += $fileSize;
                    $this->log("Would delete: {$file}");
                }
            }
        }

        if ($deletedCount > 0) {
            $action = $this->dryRun ? 'Would delete' : 'Deleted';
            $this->log("{$action} {$deletedCount} file(s), freed " . $this->formatBytes($totalSize));
        } else {
            $this->log("No old files found to clean up.");
        }
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }

        if ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }

        return $bytes . ' bytes';
    }

    private function log(string $message): void
    {
        $timestamp = date('Y-m-d H:i:s');
        echo "[{$timestamp}] {$message}\n";
    }
}

// Command line argument parsing
$maxAgeHours = 1;
$dryRun = false;

if (isset($argv)) {
    foreach ($argv as $arg) {
        if (strpos($arg, '--max-age-hours=') === 0) {
            $maxAgeHours = (int) substr($arg, 16);
        }

        if ($arg === '--dry-run') {
            $dryRun = true;
        }

        if ($arg === '--help' || $arg === '-h') {
            echo "Usage: php cleanup.php [--max-age-hours=1] [--dry-run] [--help]\n";
            echo "\n";
            echo "Options:\n";
            echo "  --max-age-hours=N  Delete files older than N hours (default: 1)\n";
            echo "  --dry-run          Show what would be deleted without actually deleting\n";
            echo "  --help, -h         Show this help message\n";
            echo "\n";
            echo "Examples:\n";
            echo "  php cleanup.php                    # Delete files older than 1 hour\n";
            echo "  php cleanup.php --max-age-hours=6  # Delete files older than 6 hours\n";
            echo "  php cleanup.php --dry-run          # Preview what would be deleted\n";
            exit(0);
        }
    }
}

// Run the cleanup
try {
    $cleanup = new CleanupUtility($maxAgeHours, $dryRun);
    $cleanup->run();
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
