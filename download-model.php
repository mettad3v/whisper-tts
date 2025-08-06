<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Codewithkyrian\Whisper\ModelLoader;

/**
 * Model Download Script
 * 
 * Downloads the Whisper model before first use to avoid timeouts
 */

echo "Whisper Model Download Script\n";
echo "============================\n\n";

$modelName = 'small.en';
$modelsDir = __DIR__ . '/models';

echo "Model: {$modelName}\n";
echo "Directory: {$modelsDir}\n";
echo "Expected size: ~500MB\n\n";

try {
    echo "Checking if model already exists...\n";

    $expectedModelFile = $modelsDir . '/ggml-' . $modelName . '.bin';

    if (file_exists($expectedModelFile)) {
        $size = filesize($expectedModelFile);
        $sizeFormatted = round($size / 1024 / 1024, 2) . ' MB';
        echo "✅ Model already exists: {$expectedModelFile} ({$sizeFormatted})\n";
        echo "✅ Ready to use!\n";
        exit(0);
    }

    echo "Model not found. Starting download...\n";
    echo "This may take several minutes depending on your internet connection.\n";
    echo "Download progress will be shown below:\n\n";

    $startTime = time();

    // Start the download in the background and monitor progress
    $modelPath = $modelsDir . '/ggml-' . $modelName . '.bin';

    // Create a background process to download the model
    $downloadProcess = proc_open(
        'php -r "require_once __DIR__ . \'/vendor/autoload.php\'; use Codewithkyrian\\Whisper\\ModelLoader; ModelLoader::loadModel(\'' . $modelName . '\', \'' . $modelsDir . '\');"',
        [
            0 => ['pipe', 'r'],  // stdin
            1 => ['pipe', 'w'],  // stdout
            2 => ['pipe', 'w']   // stderr
        ],
        $pipes,
        __DIR__
    );

    if (!is_resource($downloadProcess)) {
        throw new RuntimeException('Failed to start download process');
    }

    // Close stdin
    fclose($pipes[0]);

    // Monitor progress by checking file size
    $expectedSize = 465 * 1024 * 1024; // ~465MB for small.en
    $lastSize = 0;
    $progressChars = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
    $progressIndex = 0;

    echo "Progress: [                    ] 0% (0 MB / ~465 MB)\r";

    while (true) {
        $procStatus = proc_get_status($downloadProcess);

        if (file_exists($modelPath)) {
            $currentSize = filesize($modelPath);

            if ($currentSize > $lastSize) {
                $lastSize = $currentSize;
                $percentage = min(100, round(($currentSize / $expectedSize) * 100, 1));
                $mbCurrent = round($currentSize / 1024 / 1024, 1);

                // Create progress bar
                $barLength = 20;
                $filledLength = round(($percentage / 100) * $barLength);
                $bar = str_repeat('█', $filledLength) . str_repeat('░', $barLength - $filledLength);

                // Spinning indicator
                $spinner = $progressChars[$progressIndex % count($progressChars)];
                $progressIndex++;

                echo "Progress: [{$bar}] {$percentage}% ({$mbCurrent} MB / ~465 MB) {$spinner}\r";
            }
        }

        if (!$procStatus['running']) {
            break;
        }

        usleep(250000); // 0.25 seconds
    }

    // Get any output or errors
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    $returnCode = proc_close($downloadProcess);

    echo "\n"; // New line after progress bar

    if ($returnCode !== 0) {
        throw new RuntimeException("Download failed with exit code {$returnCode}. Error: {$errors}");
    }

    $endTime = time();
    $duration = $endTime - $startTime;

    if (file_exists($modelPath)) {
        $size = filesize($modelPath);
        $sizeFormatted = round($size / 1024 / 1024, 2) . ' MB';

        echo "✅ Model downloaded successfully!\n";
        echo "📁 Path: {$modelPath}\n";
        echo "📏 Size: {$sizeFormatted}\n";
        echo "⏱️ Duration: {$duration} seconds\n";
        echo "\n✅ Your transcription app is now ready to use!\n";
    } else {
        echo "❌ Model download may have failed. File not found at expected location.\n";
        exit(1);
    }
} catch (Exception $e) {
    echo "❌ Error downloading model: " . $e->getMessage() . "\n";
    echo "\nPossible solutions:\n";
    echo "- Check your internet connection\n";
    echo "- Ensure you have enough disk space (~500MB)\n";
    echo "- Verify write permissions on the models/ directory\n";
    echo "- Try running the script again\n";
    exit(1);
}
