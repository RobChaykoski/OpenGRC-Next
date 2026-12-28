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

// A CI job that deliberately runs against MySQL/PostgreSQL sets this so its
// database connection variables survive the local default. The test-safe
// cache/session/mail/queue drivers are still forced: a workstation with
// CACHE_DRIVER=file in its environment would otherwise share cached access
// rules between parallel test processes and make unrelated tests flaky.
if (getenv('OPENGRC_TEST_PRESET') === '1') {
    $overrides = [
        'APP_ENV' => 'testing',
        'CACHE_DRIVER' => 'array',
        'MAIL_MAILER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'SESSION_DRIVER' => 'array',
    ];
}

foreach ($overrides as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

require __DIR__.'/../vendor/autoload.php';
