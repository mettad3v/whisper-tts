<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Codewithkyrian\Whisper\Whisper;
use Codewithkyrian\Whisper\ModelLoader;

/**
 * Health Check Endpoint
 * 
 * Verifies that the whisper.php setup is working correctly
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

try {
    $checks = [
        'php_version' => PHP_VERSION,
        'ffi_enabled' => extension_loaded('ffi'),
        'models_dir_exists' => is_dir(__DIR__ . '/models'),
        'models_dir_writable' => is_writable(__DIR__ . '/models'),
        'temp_audio_dir_exists' => is_dir(__DIR__ . '/temp_audio'),
        'temp_audio_dir_writable' => is_writable(__DIR__ . '/temp_audio'),
        'whisper_class_exists' => class_exists(Whisper::class),
        'model_loader_exists' => class_exists(ModelLoader::class)
    ];

    $allGood = array_reduce($checks, function ($carry, $check) {
        return $carry && ($check === true || is_string($check));
    }, true);

    echo json_encode([
        'status' => $allGood ? 'healthy' : 'unhealthy',
        'timestamp' => date('c'),
        'checks' => $checks
    ], JSON_PRETTY_PRINT);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage(),
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT);
}
