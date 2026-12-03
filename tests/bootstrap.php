<?php

/**
 * Test bootstrap.
 *
 * A developer machine can have DB_DATABASE, APP_ENV or a cache driver set as a
 * real environment variable. PHPUnit's <env> entries do not always win against
 * $_SERVER, and Laravel reads that before the config is built. Set the values
 * here, before the framework boots, so a test run can never touch the local
 * development database.
 */
$overrides = [
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'CACHE_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'SESSION_DRIVER' => 'array',
];

// A CI job that deliberately runs against MySQL sets this so its service
// credentials survive the local default. It is the only supported escape hatch;
// without it, a stray host DB_DATABASE cannot redirect the suite.
if (getenv('OPENGRC_TEST_PRESET') === '1') {
    $overrides = ['APP_ENV' => 'testing'];
}

foreach ($overrides as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

require __DIR__.'/../vendor/autoload.php';
