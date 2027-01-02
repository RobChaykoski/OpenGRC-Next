<?php

use App\Services\Frameworks\OscalCsvImporter;

/**
 * Framework provenance and licensing register.
 *
 * Every control library shipped with OpenGRC is listed here: where it came from,
 * what its licence allows, and how many controls to expect. `opengrc:framework-audit`
 * validates imported data against this file, so provenance and content cannot
 * drift apart silently.
 *
 * See docs/grc/framework-catalog.md for the human-readable version.
 */
return [

    'standards' => [

        'CSCv8' => [
            'name' => 'CIS Critical Security Controls v8',
            'authority' => 'Center for Internet Security',
            'licence' => 'CIS Terms of Use',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.cisecurity.org/controls/v8-1',
            'data' => 'resources/data/csc8.csv',
            'seeder' => 'CSCSeeder',
            'expected_controls' => 18,
            'note' => 'Free to use with attribution; check CIS terms before redistributing the control text in a commercial product. CIS Controls v8.1 (June 2024) is the current release: it keeps 18 controls and 153 safeguards, adds the Govern function and aligns to NIST CSF 2.0. The shipped CSV carries the 18-control v8 baseline; review v8.1 text against a licensed copy before replacing it.',
        ],

        'CIS-CSC-IG1' => [
            'name' => 'CIS Critical Security Controls v8 - Implementation Group 1',
            'authority' => 'Center for Internet Security',
            'licence' => 'CIS Terms of Use',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.cisecurity.org/controls/v8-1',
            'data' => 'resources/data/CIS-CSC-All.csv',
            'seeder' => 'CISCSCSeeder',
            'expected_controls' => null,
            'note' => 'Derived from the full control set; counts vary with the CIS mapping revision. CIS Controls v8.1 is current and backwards compatible with this v8-derived export.',
        ],

        'CIS-CSC-IG2' => [
            'name' => 'CIS Critical Security Controls v8 - Implementation Group 2',
            'authority' => 'Center for Internet Security',
            'licence' => 'CIS Terms of Use',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.cisecurity.org/controls/v8',
            'data' => 'resources/data/CIS-CSC-All.csv',
            'seeder' => 'CISCSCSeeder',
            'expected_controls' => null,
            'note' => 'Superset of IG1.',
        ],

        'CIS-CSC-IG3' => [
            'name' => 'CIS Critical Security Controls v8 - Implementation Group 3',
            'authority' => 'Center for Internet Security',
            'licence' => 'CIS Terms of Use',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.cisecurity.org/controls/v8',
            'data' => 'resources/data/CIS-CSC-All.csv',
            'seeder' => 'CISCSCSeeder',
            'expected_controls' => null,
            'note' => 'Superset of IG2.',
        ],

        '800-53 (Low)' => [
            'name' => 'NIST SP 800-53 Rev. 5 - Low Baseline (legacy bundle)',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/53/r5/upd1/final',
            'data' => 'resources/data/sp80053Low.csv',
            'seeder' => 'SP80053LowSeeder',
            'expected_controls' => 186,
            'note' => 'Legacy bundle retained for existing programmes. Use NIST-800-53B-Low for a fresh import; it is generated from the official OSCAL baseline and matches the published count.',
        ],

        'NIST-800-53r5' => [
            'name' => 'NIST SP 800-53 Rev. 5 - Full Control Catalogue',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/53/r5/upd1/final',
            'data' => 'resources/data/nist-sp800-53r5.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://csrc.nist.gov/pubs/sp/800/53/r5/upd1/final',
            'description' => 'The complete NIST SP 800-53 Rev. 5.2.0 security and privacy control catalogue, including control enhancements. Withdrawn controls are omitted. Generated from the NIST OSCAL catalog; see scripts/oscal-to-csv.php.',
            'expected_controls' => 1014,
            'note' => 'Public domain in the United States. NIST requests attribution and does not endorse OpenGRC. Some NIST publications quote third-party material that is excluded from this bundle.',
        ],

        'NIST-800-53B-Low' => [
            'name' => 'NIST SP 800-53B - Low Baseline',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'data' => 'resources/data/nist-sp800-53b-low.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'description' => 'The NIST SP 800-53B low-impact baseline, generated from the official resolved OSCAL profile (SP 800-53 Rev. 5.2.0).',
            'expected_controls' => 149,
            'note' => 'Baselines select controls; they do not replace the full catalogue. Public domain in the United States.',
        ],

        'NIST-800-53B-Moderate' => [
            'name' => 'NIST SP 800-53B - Moderate Baseline',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'data' => 'resources/data/nist-sp800-53b-moderate.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'description' => 'The NIST SP 800-53B moderate-impact baseline, generated from the official resolved OSCAL profile (SP 800-53 Rev. 5.2.0).',
            'expected_controls' => 287,
            'note' => 'Baselines select controls; they do not replace the full catalogue. Public domain in the United States.',
        ],

        'NIST-800-53B-High' => [
            'name' => 'NIST SP 800-53B - High Baseline',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'data' => 'resources/data/nist-sp800-53b-high.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'description' => 'The NIST SP 800-53B high-impact baseline, generated from the official resolved OSCAL profile (SP 800-53 Rev. 5.2.0).',
            'expected_controls' => 370,
            'note' => 'Baselines select controls; they do not replace the full catalogue. Public domain in the United States.',
        ],

        'NIST-800-53B-Privacy' => [
            'name' => 'NIST SP 800-53B - Privacy Baseline',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'data' => 'resources/data/nist-sp800-53b-privacy.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'description' => 'The NIST SP 800-53B privacy baseline, generated from the official resolved OSCAL profile. Use it with an impact baseline, not on its own.',
            'expected_controls' => 96,
            'note' => 'Public domain in the United States.',
        ],

        'NIST-800-172r3' => [
            'name' => 'NIST SP 800-172 Rev. 3 - Enhanced Security Requirements for CUI',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/172/r3/final',
            'data' => 'resources/data/nist-sp800-172r3.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://csrc.nist.gov/pubs/sp/800/172/r3/final',
            'description' => 'Enhanced security requirements for protecting controlled unclassified information in critical programmes and high-value assets. Rev. 3 final (May 2026), generated from NIST OSCAL content; withdrawn requirements are omitted.',
            'expected_controls' => 103,
            'note' => 'Pairs with SP 800-171 Rev. 3. Rev. 3 final was published 13 May 2026 (103 active enhanced requirements; 12 withdrawn requirements omitted). Public domain in the United States.',
        ],

        'NIST-CSF-2.0' => [
            'name' => 'NIST Cybersecurity Framework 2.0',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://www.nist.gov/cyberframework',
            'data' => 'resources/data/nist-csf-2.0.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://www.nist.gov/cyberframework',
            'description' => 'The NIST Cybersecurity Framework 2.0 functions, categories, and subcategories, generated from the official OSCAL catalog (v1.2.1).',
            'expected_controls' => 128,
            'note' => 'Outcome-based, not prescriptive. Map subcategories to SP 800-53 controls rather than treating them as duplicates.',
        ],

        'NIST-AI-RMF-1.0' => [
            'name' => 'NIST AI Risk Management Framework 1.0',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://www.nist.gov/itl/ai-risk-management-framework',
            'data' => 'resources/data/nist-ai-rmf-1.0.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://www.nist.gov/itl/ai-risk-management-framework',
            'description' => 'The NIST AI Risk Management Framework 1.0 functions, categories, and subcategories, generated from NIST OSCAL content.',
            'expected_controls' => 91,
            'note' => 'Voluntary framework. Pair with NIST AI 600-1 for generative AI risk and with your own AI policy.',
        ],

        '800-171r2' => [
            'name' => 'NIST SP 800-171 Rev. 2',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/171/r2/upd1/final',
            'data' => 'resources/data/sp800-171r2.csv',
            'seeder' => 'SP800171r2Seeder',
            'expected_controls' => 110,
            'note' => 'Superseded by Rev. 3 for new assessments; kept for existing programmes.',
        ],

        '800-171r3' => [
            'name' => 'NIST SP 800-171 Rev. 3',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/171/r3/final',
            'data' => 'resources/data/sp800-171r3.csv',
            'seeder' => 'SP800171r3Seeder',
            'expected_controls' => 97,
            'note' => 'Current revision. Requirements map to SP 800-53 controls.',
        ],

        '800-218' => [
            'name' => 'NIST SP 800-218 - Secure Software Development Framework',
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/218/final',
            'data' => 'resources/data/sp800-218.csv',
            'seeder' => 'SP800218Seeder',
            'expected_controls' => 42,
            'note' => 'Practice-based; use for secure SDLC programmes and SSDF attestations.',
        ],

        'CMMC 2.0 - Level 2' => [
            'name' => 'CMMC 2.0 Level 2',
            'authority' => 'US Department of Defense',
            'licence' => 'Derived from NIST SP 800-171 (public domain)',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.acq.osd.mil/cmmc/',
            'data' => 'resources/data/CMMC-2-L2.csv',
            'seeder' => 'CMMC2L2Seeder',
            'expected_controls' => 110,
            'note' => 'Assessment guidance is DoD material; the control set mirrors NIST SP 800-171 Rev. 2 (110 requirements). As of December 2026 Phase I self-assessments remain in effect; the Department of War suspended Phase II (C3PAO) requirements on 13 July 2026 and a Rev. 2 to Rev. 3 transition rule is pending. Do not bundle assessment guides.',
        ],

        'DFARS 252.204' => [
            'name' => 'DFARS 252.204-7012',
            'authority' => 'US Department of Defense',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://www.acquisition.gov/dfars',
            'data' => 'resources/data/DFAR-252-204.csv',
            'seeder' => 'DFARS252204Seeder',
            'expected_controls' => 16,
            'note' => 'Contract clause requirements, not a full control framework.',
        ],

        'HIPAA-Security' => [
            'name' => 'HIPAA Security Rule',
            'authority' => 'US Department of Health and Human Services',
            'licence' => 'Public domain (US regulation)',
            'redistributable' => 'yes',
            'provenance' => 'https://www.hhs.gov/hipaa/for-professionals/security/',
            'data' => 'resources/data/hipaa-security-rule.csv',
            'seeder' => 'HipaaSeeder',
            'expected_controls' => 49,
            'note' => 'Administrative, physical, and technical safeguards.',
        ],

        'TSC2017a' => [
            'name' => 'Trust Services Criteria 2017',
            'authority' => 'AICPA',
            'licence' => 'AICPA copyright - not freely redistributable',
            'redistributable' => 'review',
            'provenance' => 'https://www.aicpa-cima.com/resources/download/2017-trust-services-criteria-with-revised-points-of-focus-2022',
            'data' => 'resources/data/TSC2017.csv',
            'seeder' => 'TSC2017Seeder',
            'expected_controls' => 61,
            'note' => 'Licensing must be reviewed before redistribution. Common criteria are widely quoted, but the published criteria set is AICPA material. The current criteria are the 2017 TSC with revised points of focus (2022); an exposure draft of proposed 2027 criteria was issued for comment in late 2026 and is not yet in force.',
        ],

        'OWASP-WSTG-v42' => [
            'name' => 'OWASP Web Security Testing Guide v4.2',
            'authority' => 'OWASP Foundation',
            'licence' => 'CC BY-SA 4.0',
            'redistributable' => 'conditional',
            'provenance' => 'https://github.com/OWASP/wstg/tree/v4.2',
            'data' => 'resources/data/owasp-wstg-v42.csv',
            'importer' => OscalCsvImporter::class,
            'reference_url' => 'https://wstg.owasp.org/v4.2/',
            'description' => 'OWASP Web Security Testing Guide (WSTG) v4.2: 97 test scenarios across 12 categories (Information Gathering, Configuration and Deployment Management, Identity Management, Authentication, Authorization, Session Management, Input Validation, Error Handling, Weak Cryptography, Business Logic, Client-side and API Testing).',
            'expected_controls' => 97,
            'note' => 'Creative Commons Attribution-ShareAlike 4.0: ship with attribution and share-alike notice (resources/data/OWASP-WSTG-v42-NOTICE.txt and LICENSE.txt). Generated from the official OWASP/wstg v4.2 tag by scripts/wstg-to-csv.php using checklist/Testing_Checklist.md (97 unique scenarios; the duplicate legacy Buffer Overflow page in the tag is skipped; merged scenario markers are retained). WSTG v5.0 is still in development on master as of 2 January 2027; v4.2 is the current stable release.',
        ],

    ],

    /*
     * Bundles reference source documents by filename. OpenGRC does not ship the
     * documents themselves, which keeps copyrighted standards out of the repo.
     * Users supply their own licensed copies.
     *
     * A bundle is provenance metadata only. It is not an importable framework:
     * there is no `data` key and no seeder, because the text is not ours to ship.
     */
    'bundles' => [
        'ISO-27001' => [
            'authority' => 'ISO/IEC',
            'licence' => 'Commercial - purchase required',
            'redistributable' => 'no',
            'provenance' => 'https://www.iso.org/standard/27001',
            'note' => 'ISO/IEC 27001:2022, with Amendment 1:2024 (climate action changes). Purchase from ISO or a national member body. Not bundled.',
        ],
        'ISO-27002' => [
            'authority' => 'ISO/IEC',
            'licence' => 'Commercial - purchase required',
            'redistributable' => 'no',
            'provenance' => 'https://www.iso.org/standard/75652.html',
            'note' => 'ISO/IEC 27002:2022 implementation guidance. Reference it; do not copy the control text.',
        ],
        'ISO-27701' => [
            'authority' => 'ISO/IEC',
            'licence' => 'Commercial - purchase required',
            'redistributable' => 'no',
            'provenance' => 'https://www.iso.org/standard/85819.html',
            'note' => 'ISO/IEC 27701:2025 (2nd edition, October 2025) is a standalone privacy information management system standard, replacing the withdrawn 2019 extension to 27001/27002. Purchase required; do not copy the control text.',
        ],
        'ISO-42001' => [
            'authority' => 'ISO/IEC',
            'licence' => 'Commercial - purchase required',
            'redistributable' => 'no',
            'provenance' => 'https://www.iso.org/standard/81230.html',
            'note' => 'AI management system. Pair with your own AI policy and NIST AI RMF; do not bundle the text.',
        ],
        'PCI-DSS' => [
            'authority' => 'PCI SSC',
            'licence' => 'Free download, redistribution restricted',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.pcisecuritystandards.org/document_library/',
            'note' => 'PCI DSS v4.0.1 is the only active version (v4.0 retired 31 December 2024; future-dated requirements became mandatory 31 March 2025). The standard is free to download but the PCI SSC licence restricts redistribution. Import a licensed copy locally. A successor is not expected before 2028.',
        ],
        'CSA-CCM' => [
            'authority' => 'Cloud Security Alliance',
            'licence' => 'Free download with registration; redistribution restricted',
            'redistributable' => 'conditional',
            'provenance' => 'https://cloudsecurityalliance.org/artifacts/cloud-controls-matrix-v4',
            'note' => 'CCM v4.0.1. Use the CSA mapping to ISO/IEC 27001 and STAR; do not bundle the matrix text.',
        ],
        'CMMC-2-L1' => [
            'authority' => 'US Department of Defense',
            'licence' => 'Derived from FAR 52.204-21 (US Government work)',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.acq.osd.mil/cmmc/',
            'note' => 'Fifteen Level 1 practices. They are already present in the CMMC Level 2 bundle; no separate import is needed.',
        ],
        'CMMC-2-L3' => [
            'authority' => 'US Department of Defense',
            'licence' => 'Derived from NIST SP 800-172 (US Government work)',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.acq.osd.mil/cmmc/',
            'note' => 'CMMC Level 3 selects requirements from NIST SP 800-172 (February 2021 edition) under 32 CFR 170.14, not the May 2026 Rev. 3. Phase II is suspended as of 13 July 2026; the assessment guide is DoD material; do not bundle it.',
        ],
        'SOC2-Type2' => [
            'authority' => 'AICPA',
            'licence' => 'AICPA copyright',
            'redistributable' => 'no',
            'provenance' => 'https://www.aicpa-cima.com/topic/audit-assurance/audit-and-assurance-greater-than-soc-2',
            'note' => 'Report content is client-specific and confidential; the criteria are AICPA copyright. The 2017 TSC with 2022 points of focus remain current; proposed 2027 criteria are out for comment.',
        ],
        '800-171' => [
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/171/r3/final',
            'note' => 'Already shipped as 800-171r3; this bundle entry exists for programme references.',
        ],
        '800-53-Low' => [
            'authority' => 'NIST',
            'licence' => 'Public domain (US Government work)',
            'redistributable' => 'yes',
            'provenance' => 'https://csrc.nist.gov/pubs/sp/800/53b/final',
            'note' => 'Already shipped as NIST-800-53B-Low; this bundle entry exists for programme references.',
        ],
        'HIPAA-Security' => [
            'authority' => 'HHS',
            'licence' => 'Public domain (US regulation)',
            'redistributable' => 'yes',
            'provenance' => 'https://www.hhs.gov/hipaa/for-professionals/security/',
            'note' => 'Already shipped as HIPAA-Security.',
        ],
        'CSCv8' => [
            'authority' => 'CIS',
            'licence' => 'CIS Terms of Use',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.cisecurity.org/controls/v8-1',
            'note' => 'Already shipped as CSCv8. CIS Controls v8.1 is current and backwards compatible with v8; the CIS terms restrict redistribution.',
        ],
        'COBIT-2019' => [
            'authority' => 'ISACA',
            'licence' => 'Commercial - purchase required',
            'redistributable' => 'no',
            'provenance' => 'https://www.isaca.org/resources/cobit',
            'note' => 'COBIT 2019: 40 governance and management objectives across five domains (EDM, APO, BAI, DSS, MEA). Purchase from ISACA; import a licensed local copy. Do not bundle the text.',
        ],
        'OCTAVE' => [
            'authority' => 'Carnegie Mellon University / SEI',
            'licence' => 'Free to download; redistribution restricted',
            'redistributable' => 'conditional',
            'provenance' => 'https://www.sei.cmu.edu/library/introducing-octave-allegro-improving-the-information-security-risk-assessment-process',
            'note' => 'OCTAVE Allegro is an eight-step risk assessment method with worksheets, not a control catalogue. Use it to structure an assessment and record the output in the risk register; do not model the worksheets as controls or bundle the guide.',
        ],
        'SCF' => [
            'authority' => 'Secure Controls Framework Council',
            'licence' => 'CC BY-ND 4.0 (attribution, no derivatives)',
            'redistributable' => 'conditional',
            'provenance' => 'https://securecontrolsframework.com/',
            'note' => 'SCF: 34 domains, 1,500+ controls, quarterly releases. Free to share verbatim with attribution; do not modify, merge or generate derivative control text, including with AI. Import the published CSV/OSCAL unmodified and review before bundling.',
        ],
    ],

];
