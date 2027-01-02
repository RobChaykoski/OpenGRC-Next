#!/usr/bin/env php
<?php

/**
 * Convert the OWASP Web Security Testing Guide (WSTG) v4.2 source into the
 * Code,Title,Description,Discussion CSV shape OpenGRC imports.
 *
 * The WSTG is published by the OWASP Foundation under CC BY-SA 4.0. The CSV
 * this script writes is an adaptation of that source and remains under
 * CC BY-SA 4.0; see resources/data/OWASP-WSTG-v42-NOTICE.txt and
 * resources/data/OWASP-WSTG-v42-LICENSE.txt.
 *
 * Usage:
 *   php scripts/wstg-to-csv.php <wstg-v4.2-root> <output.csv>
 *
 * The script is deterministic: the same WSTG checkout produces the same CSV.
 * It follows checklist/Testing_Checklist.md as the authoritative list of test
 * scenarios. Legacy files not listed there (for example the duplicate
 * WSTG-INPV-13 Buffer Overflow page in the v4.2 tag) are skipped.
 */
if ($argc < 3) {
    fwrite(STDERR, "Usage: php scripts/wstg-to-csv.php <wstg-v4.2-root> <output.csv>\n");
    exit(1);
}

$root = rtrim($argv[1], '/\\');
$output = $argv[2];
$checklist = $root.'/checklist/Testing_Checklist.md';
$documentRoot = $root.'/document/4-Web_Application_Security_Testing';

if (! is_dir($root) || ! is_file($checklist) || ! is_dir($documentRoot)) {
    fwrite(STDERR, "WSTG v4.2 root not found or incomplete: {$root}\n");
    exit(1);
}

$entries = parseChecklist($checklist);

if ($entries === []) {
    fwrite(STDERR, "No test identifiers found in {$checklist}\n");
    exit(1);
}

$candidates = collectScenarios($documentRoot, $entries);
$skipped = [];

foreach ($entries as $id => &$entry) {
    $matches = $candidates[$id] ?? [];

    if ($matches === []) {
        fwrite(STDERR, "No source markdown found for {$id} ({$entry['name']})\n");
        exit(1);
    }

    $choice = null;

    foreach ($matches as $candidate) {
        if (strcasecmp($candidate['title'], $entry['name']) === 0) {
            $choice = $candidate;

            break;
        }
    }

    if ($choice === null) {
        foreach ($matches as $candidate) {
            if ($candidate['hasSummary']) {
                $choice = $candidate;

                break;
            }
        }
    }

    $choice ??= $matches[0];
    $entry['file'] = $choice['path'];

    foreach ($matches as $candidate) {
        if ($candidate['path'] !== $choice['path']) {
            $skipped[] = basename($candidate['path'])." ({$id}, not in checklist selection)";
        }
    }
}
unset($entry);

$rows = [];

foreach ($entries as $id => $entry) {
    $raw = (string) file_get_contents($entry['file']);
    [$preamble, $sections] = splitSections($raw);

    $summary = $sections['Summary'] ?? null;
    $description = $summary !== null
        ? markdownToText($summary)
        : markdownToText(preambleBody($preamble));

    $discussionParts = [];

    foreach ($sections as $heading => $body) {
        if (strcasecmp($heading, 'Summary') === 0) {
            continue;
        }

        if (in_array(strtolower($heading), ['references', 'tools'], true)) {
            continue;
        }

        $text = markdownToText($body);

        if ($text === '') {
            continue;
        }

        $discussionParts[] = $heading."\n".$text;
    }

    $discussion = trim(implode("\n\n", $discussionParts));

    if ($description === '') {
        $description = $discussion;
    }

    if ($description === '') {
        fwrite(STDERR, "Empty description for {$id}\n");
        exit(1);
    }

    $rows[] = [
        'code' => $id,
        'title' => $entry['name'],
        'description' => $description,
        'discussion' => $discussion,
    ];
}

$handle = fopen($output, 'wb');

if ($handle === false) {
    fwrite(STDERR, "Cannot write: {$output}\n");
    exit(1);
}

fputcsv($handle, ['Code', 'Title', 'Description', 'Discussion'], ',', '"', '');

foreach ($rows as $row) {
    fputcsv($handle, $row, ',', '"', '');
}

fclose($handle);

foreach ($skipped as $item) {
    fwrite(STDERR, "Skipped {$item}\n");
}

fwrite(STDOUT, sprintf("%s: %d test scenario(s)\n", $output, count($rows)));

/**
 * @return array<string, array{name: string, file: string|null}>
 */
function parseChecklist(string $path): array
{
    $entries = [];

    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\|\s*(WSTG-[A-Z]+-\d+)\s*\|\s*([^|]+?)\s*\|/', $line, $matches) !== 1) {
            continue;
        }

        $id = trim($matches[1]);
        $name = trim($matches[2]);

        if (isset($entries[$id])) {
            fwrite(STDERR, "Duplicate checklist identifier {$id}\n");
            exit(1);
        }

        $entries[$id] = ['name' => $name, 'file' => null];
    }

    return $entries;
}

/**
 * @param  array<string, array{name: string, file: string|null}>  $entries
 * @return array<string, array<int, array{path: string, title: string, hasSummary: bool}>>
 */
function collectScenarios(string $documentRoot, array $entries): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($documentRoot, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'md') {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    $candidates = [];

    foreach ($files as $path) {
        $raw = (string) file_get_contents($path);

        if (preg_match('/^\|\s*(WSTG-[A-Z]+-\d+)\s*\|/m', $raw, $idMatch) !== 1) {
            continue;
        }

        $id = trim($idMatch[1]);

        if (! isset($entries[$id])) {
            continue;
        }

        $title = '';

        if (preg_match('/^#\s+(.+)$/m', $raw, $titleMatch) === 1) {
            $title = trim($titleMatch[1]);
        }

        $candidates[$id][] = [
            'path' => $path,
            'title' => $title,
            'hasSummary' => preg_match('/^##\s+Summary\s*$/m', $raw) === 1,
        ];
    }

    return $candidates;
}

/**
 * @return array{0: array<int, string>, 1: array<string, string>}
 */
function splitSections(string $raw): array
{
    $lines = preg_split('/\R/u', $raw) ?: [];
    $preamble = [];
    $sections = [];
    $current = null;
    $buffer = [];
    $inFence = false;

    foreach ($lines as $line) {
        if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
            $inFence = ! $inFence;

            if ($current === null) {
                $preamble[] = $line;
            } else {
                $buffer[] = $line;
            }

            continue;
        }

        if (! $inFence && preg_match('/^##\s+(.+?)\s*$/', $line, $matches) === 1) {
            if ($current !== null) {
                appendSection($sections, $current, $buffer);
            }

            $current = trim($matches[1]);
            $buffer = [];

            continue;
        }

        if ($current === null) {
            $preamble[] = $line;
        } else {
            $buffer[] = $line;
        }
    }

    if ($current !== null) {
        appendSection($sections, $current, $buffer);
    }

    return [$preamble, $sections];
}

/**
 * @param  array<string, string>  $sections
 * @param  array<int, string>  $buffer
 */
function appendSection(array &$sections, string $heading, array $buffer): void
{
    $body = trim(implode("\n", $buffer));

    if (isset($sections[$heading])) {
        $sections[$heading] = trim($sections[$heading]."\n\n".$body);

        return;
    }

    $sections[$heading] = $body;
}

/**
 * Body text of a merged/removed scenario that has no Summary section.
 *
 * @param  array<int, string>  $preamble
 */
function preambleBody(array $preamble): string
{
    $keep = [];

    foreach ($preamble as $line) {
        if (preg_match('/^#\s+/', $line) === 1 || preg_match('/^\s*\|/', $line) === 1) {
            continue;
        }

        $keep[] = $line;
    }

    return implode("\n", $keep);
}

function markdownToText(string $markdown): string
{
    $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
    $lines = explode("\n", $markdown);
    $output = [];
    $inFence = false;
    $fenceChar = '';

    foreach ($lines as $line) {
        $trimmed = trim($line);

        if (preg_match('/^(```+|~~~+)/', $trimmed, $matches) === 1) {
            if (! $inFence) {
                $inFence = true;
                $fenceChar = $matches[1][0];
            } elseif ($trimmed[0] === $fenceChar) {
                $inFence = false;
            }

            continue;
        }

        if ($inFence) {
            $output[] = rtrim($line);

            continue;
        }

        if (preg_match('/^\s*\[[^\]]+\]:\s+\S+/', $line) === 1) {
            continue;
        }

        if (preg_match('/^\s*[-*_]{3,}\s*$/', $line) === 1) {
            continue;
        }

        if (preg_match('/^\s*\|?[\s:|-]+\|?\s*$/', $line) === 1 && str_contains($line, '-')) {
            continue;
        }

        $line = preg_replace('/!\[([^\]]*)\]\((?:[^()\n]|\([^()\n]*\))*\)/u', '$1', $line) ?? $line;
        $line = preg_replace('/\[([^\]]+)\]\((?:[^()\n]|\([^()\n]*\))*\)/u', '$1', $line) ?? $line;
        $line = str_replace('`', '', $line);
        $line = str_replace(['**', '__', '~~'], '', $line);
        $line = preg_replace('/^\s{0,3}#{1,6}\s+/', '', $line) ?? $line;
        $line = preg_replace('/^\s*>\s?/', '', $line) ?? $line;
        $line = preg_replace('/^(\s*)[*+]\s+/', '$1- ', $line) ?? $line;
        $output[] = rtrim($line);
    }

    $result = [];
    $blank = false;

    foreach ($output as $line) {
        if (trim($line) === '') {
            if (! $blank) {
                $result[] = '';
            }

            $blank = true;

            continue;
        }

        $result[] = $line;
        $blank = false;
    }

    return clean(trim(implode("\n", $result)));
}

function clean(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? $text;
    $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
    $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

    return trim($text);
}
