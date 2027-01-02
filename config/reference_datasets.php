<?php

/**
 * Provenance register for external reference datasets shipped with OpenGRC.
 *
 * Reference datasets are read-only source material for research and vendor
 * discovery. They are not frameworks, control libraries, evidence records or
 * production tables: OpenGRC ships the pinned files here and exposes a
 * read-only search/validation command instead of importing every record into
 * the database.
 *
 * See docs/integrations/reference-datasets.md for the licence and usage rules.
 */
return [

    'datasets' => [

        'agent-index' => [
            'name' => 'Agent Index: AI Agents for Compliance, Security & Risk + Verified Audit Firms',
            'publisher' => 'Agent Index by Heritage Services',
            'authority' => 'Agent Index by Heritage Services',
            'version' => 'agents 0.1.24 / auditors 0.1.26',
            'generated' => '2026-10-23',
            'retrieved' => '2027-01-02',
            'licence' => 'CC BY 4.0',
            'redistributable' => 'conditional',
            'provenance' => 'https://huggingface.co/datasets/theagentindex/agent-index-grc-ai-agents-and-auditors',
            'source_url' => 'https://theagentindex.io/data/',
            'citation' => 'Agent Index by Heritage Services (https://theagentindex.io). Dataset version 0.1.24/0.1.26.',
            'files' => [
                'agents' => 'resources/data/reference/agent-index/agents.json',
                'auditors' => 'resources/data/reference/agent-index/auditors.json',
                'readme' => 'resources/data/reference/agent-index/README.md',
                'licence' => 'resources/data/reference/agent-index/LICENSE.txt',
                'notice' => 'resources/data/reference/agent-index/NOTICE.txt',
            ],
            'sha256' => [
                'agents' => '5493a0c7f1902b06956fa996c33cd9222c7396b9c094a0bad056725716f9265a',
                'auditors' => '073764742a76325b9f552708f4fcbb6348e4f16edd982b663dd509c03b75ec6a',
                'readme' => '6a6e2069c61e2d964998773fa39ee1e44384a68d11b87b17f5e5635fee28dc5b',
                'licence' => '9ba9550ad48438d0836ddab3da480b3b69ffa0aac7b7878b5a0039e7ab429411',
            ],
            'expected' => [
                'agents' => 407,
                'auditors' => 503,
                'categories' => 6,
                'frameworks' => 10,
                'regions' => 7,
            ],
            'note' => 'Public firm-level reference data for research and vendor discovery. Not a framework, control library, ranking, endorsement, vendor assessment or compliance evidence. Raw files are unmodified from the pinned snapshot; no records are loaded into production tables. Re-check upstream revisions and each record\'s last_checked date before use; do not add personal data or private contacts.',
        ],

    ],

];
