<?php

$path = __DIR__.'/wazuh_sca_baseline.json';
$decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

return is_array($decoded) ? $decoded : [
    'profile' => 'swocts-sca-baseline-v1',
    'families' => [],
    'checks' => ['linux' => [], 'windows' => []],
];
