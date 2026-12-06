#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Generate the CCI to NIST SP 800-53 control map from DISA's CCI list.
 *
 * Only a CCI whose Rev. 5 references name exactly one base control is written.
 * Everything else is counted and left out: an ambiguous CCI is a review task,
 * not a guess. Base controls only; an enhancement is not mapped here.
 *
 * usage:
 *   php scripts/cci-to-csv.php path/to/U_CCI_List.xml [out.csv]
 *
 * The DISA list is public domain. Record the version from the file's metadata
 * in config/stig.php when the output is replaced.
 */
$source = $argv[1] ?? null;
$target = $argv[2] ?? dirname(__DIR__).'/resources/data/disa-cci-controls.csv';

if ($source === null || ! is_file($source)) {
    fwrite(STDERR, "usage: php scripts/cci-to-csv.php <U_CCI_List.xml> [out.csv]\n");
    exit(2);
}

$previous = libxml_use_internal_errors(true);
$xml = simplexml_load_file($source, SimpleXMLElement::class, LIBXML_NONET);
$error = libxml_get_last_error();
libxml_clear_errors();
libxml_use_internal_errors($previous);

if ($xml === false) {
    $reason = is_object($error) ? trim((string) $error->message) : 'unknown error';
    fwrite(STDERR, "cannot read {$source}: {$reason}\n");
    exit(1);
}

$rows = [];
$ambiguous = 0;
$withoutRevision5 = 0;
$withdrawn = 0;

foreach ($xml->cci_items->cci_item as $item) {
    $id = trim((string) $item['id']);

    if ($id === '') {
        continue;
    }

    if (strtolower(trim((string) $item->status)) === 'withdrawn') {
        $withdrawn++;

        continue;
    }

    $controls = [];
    $reference = null;

    foreach ($item->references->reference ?? [] as $entry) {
        if (strcasecmp(trim((string) $entry['creator']), 'NIST') !== 0) {
            continue;
        }

        if (stripos((string) $entry['title'], 'Revision 5') === false) {
            continue;
        }

        $index = trim((string) $entry['index']);

        if ($index === '') {
            continue;
        }

        if (preg_match('/^([A-Z]{2}-\d+)/', $index, $matches) !== 1) {
            continue;
        }

        $controls[$matches[1]] = true;
        $reference ??= $index;
    }

    if ($controls === []) {
        $withoutRevision5++;

        continue;
    }

    if (count($controls) !== 1) {
        // More than one base control is a judgement call, not a mapping.
        $ambiguous++;

        continue;
    }

    $rows[] = [$id, array_key_first($controls), $reference];
}

usort($rows, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

$handle = fopen($target, 'wb');

if ($handle === false) {
    fwrite(STDERR, "cannot write {$target}\n");
    exit(1);
}

fputcsv($handle, ['cci', 'control', 'reference']);

foreach ($rows as $row) {
    fputcsv($handle, $row);
}

fclose($handle);

printf(
    "mapped %d, ambiguous %d, no Rev. 5 %d, withdrawn %d -> %s\n",
    count($rows),
    $ambiguous,
    $withoutRevision5,
    $withdrawn,
    $target,
);

exit(0);
