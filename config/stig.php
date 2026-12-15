<?php

/*
|--------------------------------------------------------------------------
| STIG checklist evidence
|--------------------------------------------------------------------------
|
| Configuration for `opengrc:stig:ingest` and the CKL parser. See
| docs/integrations/stig-checklist.md and ADR 0066.
|
| The CCI map below is a partial seed, not the full DISA list. Every entry was
| taken from the DISA CCI list where the NIST SP 800-53 Rev. 5 reference names
| exactly one base control. A CCI that is not here is left unlinked and counted
| at ingest; it is never guessed from a title. Replace or extend the map through
| a reviewed change, not at runtime.
|
*/

return [

    'schema' => 'opengrc.stig/v1',

    'evidence_type' => 'stig-checklist',

    'source_name' => 'STIG checklist',

    // A checklist is XML from an assessor's workstation. Refuse anything larger
    // than this before handing it to the parser.
    'max_bytes' => 25 * 1024 * 1024,

    /*
    | Scheduled directory ingest
    |--------------------------------------------------------------------------
    |
    | An assessor copies `.ckl`, `.xml` or `.xccdf` files into `incoming`. The
    | scheduled command ingests each one, then moves it to `processed` or
    | `failed`. The directories are under private storage, not the public one,
    | and the command refuses symlinks and files over the size cap.
    |
    */
    'ingest' => [
        'incoming_path' => env('STIG_INCOMING_PATH', storage_path('app/stig/incoming')),
        'processed_path' => env('STIG_PROCESSED_PATH', storage_path('app/stig/processed')),
        'failed_path' => env('STIG_FAILED_PATH', storage_path('app/stig/failed')),
        'limit' => 100,
        'max_bytes' => 25 * 1024 * 1024,
    ],

    /*
    | The shipped CCI to NIST SP 800-53 map, generated from DISA's list. Only a
    | CCI whose Rev. 5 references name exactly one base control is included.
    | Set to null to use only the overrides below (tests do this).
    */
    'cci_file' => resource_path('data/disa-cci-controls.csv'),

    /*
    | Installation-specific additions or overrides. Merged with the shipped map;
    | use this for a local CCI or a reviewed correction, not for bulk data.
    */
    'cci_controls' => [],

    'mapping' => [
        'publisher' => 'DISA',
        'source' => 'U_CCI_List.xml',
        'version' => '2025-09-19',
        'url' => 'https://public.cyber.mil/stigs/cci/',
        'status' => 'generated: single unambiguous Rev. 5 base-control references',
        'method' => 'scripts/cci-to-csv.php; base controls only, no enhancement mapping',
        'generated' => '2026-12-05',
        'entries' => 3835,
        'unmapped' => 1302,
        'retrieved_at' => '2026-12-05',
    ],

    /*
    | The standard whose control codes the CCI map points at.
    */
    'standard' => 'NIST-800-53r5',

    /*
    | Findings raised from a STIG control summary use this severity. A per-check
    | CAT I/II/III severity is a later refinement; the control is the finding.
    */
    'rule_severity' => 'medium',

    /*
    | Benchmarks a rule pack can be generated for. The slug is what the evidence
    | record and the rule definition carry, so it must stay stable across
    | releases. Add a benchmark only with a fixture to match.
    */
    'benchmarks' => [
        'ws2022' => [
            'title' => 'Windows Server 2022 Security Technical Implementation Guide',
            'slug' => 'windows-server-2022-security-technical-implementation-guide',
            // Titles a scan export uses for the same benchmark. Add the exact
            // <Benchmark><title> value; matching is exact, never fuzzy.
            'aliases' => [
                'Microsoft Windows Server 2022 Security Technical Implementation Guide',
            ],
        ],
    ],

    'default_benchmark' => 'ws2022',

    /*
    | CCI to NIST SP 800-53 Rev. 5 base control. Deliberately many-to-one: a
    | control is evidenced by several CCIs. Control codes must match the
    | imported NIST-800-53r5 rows.
    */
    'cci_controls' => [
        'CCI-000052' => ['AC-9'],
        'CCI-000078' => ['PM-2'],
        'CCI-000166' => ['AU-10'],
        'CCI-000206' => ['IA-6'],
        'CCI-000274' => ['CA-7'],
        'CCI-000333' => ['CM-4'],
        'CCI-000522' => ['CP-8'],
        'CCI-000664' => ['SA-8'],
        'CCI-000818' => ['IR-3'],
        'CCI-000903' => ['MA-6'],
        'CCI-000936' => ['PE-4'],
        'CCI-001003' => ['MP-2'],
        'CCI-001082' => ['SC-2'],
        'CCI-001310' => ['SI-10'],
        'CCI-003117' => ['PL-9'],
        'CCI-003119' => ['RA-6'],
        'CCI-003796' => ['AT-6'],
        'CCI-004523' => ['PS-9'],
        'CCI-004561' => ['PT-4'],
        'CCI-005096' => ['SR-4'],
    ],

];
