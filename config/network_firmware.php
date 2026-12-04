<?php

/**
 * Reviewed firmware lifecycle catalogue.
 *
 * The network posture collector can emit `firmware.current` and
 * `firmware.endOfSupport` itself when the operator passes `--latest-version`
 * and `--supported-series`. This catalogue is the fleet-scale alternative: one
 * reviewed source of truth in OpenGRC, applied at ingest, so every device on a
 * known series is evaluated the same way.
 *
 * Rules for editing:
 *  - `latest` is the approved version for the series, not necessarily the
 *    newest build the vendor has ever published.
 *  - `supported` is the programme decision. `eol` is the vendor date when it is
 *    known; an elapsed `eol` makes a device unsupported even if `supported` was
 *    left true.
 *  - Record `checked_at` and `source` so a reader can tell when the entry was
 *    last verified. A catalogue nobody reviewed is worse than `Unknown`.
 *  - A version whose series is absent is left `Unknown` by the ingest; it is
 *    never assumed supported.
 *
 * Precedence: a fact the collector supplied wins. The catalogue fills only the
 * firmware facts the document did not carry.
 */
return [

    'version' => 1,

    'updated_at' => null,

    'vendors' => [

        'opnsense' => [
            'source' => 'https://docs.opnsense.org/releases.html',
            'series' => [
                // '24.7' => [
                //     'latest' => '24.7.11',
                //     'supported' => true,
                //     'eol' => null,
                //     'checked_at' => '2026-12-04',
                // ],
                // '23.1' => [
                //     'latest' => '23.1.11',
                //     'supported' => false,
                //     'eol' => '2024-07-31',
                //     'checked_at' => '2026-12-04',
                // ],
            ],
        ],

    ],

];
