<?php

use Illuminate\Contracts\Console\Kernel;

if (! in_array(PHP_SAPI, ['cli', 'fpm-fcgi'], true) || isset($_SERVER['REMOTE_ADDR'])) {
    http_response_code(404);
    exit(1);
}

ini_set('display_errors', '0');
$report = ['sapi' => PHP_SAPI, 'php' => PHP_VERSION];
$errors = [];

try {
    $minimum = ['8.3' => 36, '8.4' => 27, '8.5' => 12][PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION] ?? null;
    if ($minimum === null || $minimum > PHP_RELEASE_VERSION) {
        $errors[] = 'Unsupported PHP version';
    }
    $requirements = json_decode(file_get_contents(__DIR__.'/../api/composer.json'), true, flags: JSON_THROW_ON_ERROR)['require'];
    foreach (array_keys($requirements) as $requirement) {
        if (str_starts_with($requirement, 'ext-') && ! extension_loaded(substr($requirement, 4))) {
            $errors[] = 'Missing '.$requirement;
        }
    }
    foreach (['memory_limit', 'upload_max_filesize', 'post_max_size'] as $setting) {
        $report[$setting] = ini_get($setting);
    }
    if (PHP_SAPI === 'fpm-fcgi' && (ini_parse_quantity($report['upload_max_filesize']) < 16 * 1024 * 1024 || ini_parse_quantity($report['post_max_size']) < 32 * 1024 * 1024)) {
        $errors[] = 'Insufficient Web PHP upload limits';
    }

    if ($errors === []) {
        require __DIR__.'/../api/vendor/autoload.php';
        $app = require __DIR__.'/../api/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $connection = $app->make('db')->connection();
        $pdo = $connection->getPdo();
        $report['pdo_client'] = $pdo->getAttribute(PDO::ATTR_CLIENT_VERSION);
        if (! str_starts_with($report['pdo_client'], 'mysqlnd ')) {
            $errors[] = 'PDO MySQL must use mysqlnd';
        }
        $database = $connection->selectOne('SELECT VERSION() AS version, @@session.max_allowed_packet AS max_allowed_packet, @@session.sort_buffer_size AS sort_buffer_size');
        $report['mysql'] = $database;
        if (! str_starts_with($database->version, '8.0.') || (int) $database->max_allowed_packet < 64 * 1024 * 1024) {
            $errors[] = 'MySQL must be 8.0 with max_allowed_packet >= 64 MiB';
        }
        foreach ([1048576, 1572864, 4194304] as $bytes) {
            $result = $connection->selectOne("SELECT JSON_OBJECT('payload', REPEAT('x', ?)) AS document", [$bytes]);
            $document = json_decode($result->document, true, flags: JSON_THROW_ON_ERROR);
            $passed = $document['payload'] === str_repeat('x', $bytes);
            $report['large_json_reads'][$bytes] = $passed;
            if (! $passed) {
                $errors[] = 'Incomplete JSON read: '.$bytes.' bytes';
            }
        }
    }
} catch (Throwable $exception) {
    $errors[] = 'Runtime check failed: '.get_class($exception);
}

$report['ok'] = $errors === [];
$report['errors'] = $errors;
if (PHP_SAPI === 'fpm-fcgi') {
    http_response_code($report['ok'] ? 200 : 503);
    header('Content-Type: application/json');
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
exit($report['ok'] ? 0 : 1);
