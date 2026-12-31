<?php

return [
    /*
    |--------------------------------------------------------------------------
    | OpenCyberRange web base URL
    |--------------------------------------------------------------------------
    |
    | Training map evidence carries track deep links such as /exercises/linux.
    | The base URL is operator configuration, never a value from evidence, so
    | imported payloads cannot redirect users to arbitrary hosts.
    |
    */
    'url' => rtrim((string) env('OPENCYBER_RANGE_URL', 'https://ocr.swocts.com'), '/'),
];
