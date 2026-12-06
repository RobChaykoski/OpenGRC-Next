<?php

/*
|--------------------------------------------------------------------------
| Nessus patch scan evidence
|--------------------------------------------------------------------------
|
| A `.nessus` export is a credentialed patch scan: one host, many plugins, each
| with a severity. It is not a STIG checklist and it does not map per-check to a
| control, so the record carries per-host severity counts and a rule asserts the
| patch threshold on SI-2.
|
*/

return [

    'schema' => 'opengrc.nessus-patch/v1',

    'evidence_type' => 'nessus-patch',

    'source_name' => 'Nessus patch scan',

    // A full credentialed scan can be large. Refuse it before libxml sees it.
    'max_bytes' => 100 * 1024 * 1024,

    'standard' => 'NIST-800-53r5',

    /*
    | Patch remediation is SI-2. RA-5 is vulnerability monitoring, which this
    | evidence also supports, but one control keeps the first rule unambiguous.
    */
    'controls' => ['SI-2'],

    'rule_severity' => 'high',

];
