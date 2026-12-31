<?php

return [
    /*
    |--------------------------------------------------------------------------
    | OpenMetadata catalog evidence
    |--------------------------------------------------------------------------
    |
    | The catalog URL and read-only bot token are configured per evidence
    | source and stored encrypted. These settings describe how much of the
    | catalog one run may read and which tag namespaces count as a data
    | classification.
    |
    | OPENMETADATA_CLASSIFICATIONS is a comma-separated list of classification
    | root names, for example "PII,Sensitivity". A table is classified when the
    | table or any column carries a tag in one of these namespaces.
    |
    */
    'classification_names' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('OPENMETADATA_CLASSIFICATIONS', 'PII,SWOCTS'))
    ))),

    /*
    | System schemas are database metadata, not business data assets. They are
    | excluded from governance coverage and the data-asset mirror so counts
    | describe the estate, not information_schema or internal catalog tables.
    */
    'exclude_schemas' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'OPENMETADATA_EXCLUDED_SCHEMAS',
            'information_schema,pg_catalog,pg_toast,pg_temp_1,mysql,performance_schema,sys,sqlite_master,sqlite_temp_master'
        ))
    ))),

    /*
    | Metadata-only catalog services that are not live databases. They stay in
    | OpenMetadata for search, glossary and policy context, but are excluded
    | from OpenGRC's data-asset mirror, SQL compliance and catalog governance
    | evidence so synthetic training assets are not counted as production data.
    | Example: OPENMETADATA_EXCLUDED_SERVICES=OpenCyberRange
    */
    'exclude_services' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('OPENMETADATA_EXCLUDED_SERVICES', ''))
    ))),

    /*
    | Map a full OpenMetadata tag FQN to an OpenGRC data-classification code.
    | Unknown tags are still counted; they are never guessed into a code.
    */
    'tag_map' => [
        'PII.Sensitive' => 'personal_information',
        'PII.NonSensitive' => 'personal_information',
        'PII.None' => 'non_sensitive',
        'SWOCTS.Credentials' => 'secret_material',
        'SWOCTS.Financial' => 'financial_records',
        'SWOCTS.PaymentCard' => 'cardholder_data',
        'SWOCTS.Health' => 'phi',
        'SWOCTS.Student' => 'student_records',
        'SWOCTS.GovernmentId' => 'personal_information',
        'SWOCTS.Contact' => 'personal_information',
        'SWOCTS.Infrastructure' => 'infrastructure_metadata',
        'SWOCTS.AssessmentAnswerKey' => 'assessment_answer_key',
        'SWOCTS.Telemetry' => 'telemetry',
        'SWOCTS.SourceCode' => 'source_code',
        'SWOCTS.NonSensitive' => 'non_sensitive',
    ],

    /*
    | Compliance suggestion rules for the SQL compliance review page. These
    | propose a classification, sensitivity and data types from catalog tags;
    | a reviewer must accept the suggestion before a data asset is created.
    | Regulatory regimes and business criticality are never inferred.
    */
    'suggestion_rules' => [
        'PII.Sensitive' => [
            'classification' => 'personal_information',
            'sensitivity' => 4,
            'data_types' => ['pii'],
        ],
        'PII.NonSensitive' => [
            'classification' => 'personal_information',
            'sensitivity' => 3,
            'data_types' => ['pii'],
        ],
        'PII.None' => [
            'classification' => 'non_sensitive',
            'sensitivity' => 2,
            'data_types' => [],
        ],
        'SWOCTS.Credentials' => [
            'classification' => 'secret_material',
            'sensitivity' => 4,
            'data_types' => ['credentials'],
        ],
        'SWOCTS.Financial' => [
            'classification' => 'financial_records',
            'sensitivity' => 4,
            'data_types' => ['financial'],
        ],
        'SWOCTS.PaymentCard' => [
            'classification' => 'cardholder_data',
            'sensitivity' => 5,
            'data_types' => ['pci'],
        ],
        'SWOCTS.Health' => [
            'classification' => 'phi',
            'sensitivity' => 5,
            'data_types' => ['phi'],
        ],
        'SWOCTS.Student' => [
            'classification' => 'student_records',
            'sensitivity' => 4,
            'data_types' => ['pii'],
        ],
        'SWOCTS.GovernmentId' => [
            'classification' => 'personal_information',
            'sensitivity' => 4,
            'data_types' => ['pii'],
        ],
        'SWOCTS.Contact' => [
            'classification' => 'personal_information',
            'sensitivity' => 3,
            'data_types' => ['pii'],
        ],
        'SWOCTS.Infrastructure' => [
            'classification' => 'infrastructure_metadata',
            'sensitivity' => 3,
            'data_types' => [],
        ],
        'SWOCTS.AssessmentAnswerKey' => [
            'classification' => 'assessment_answer_key',
            'sensitivity' => 4,
            'data_types' => [],
        ],
        'SWOCTS.Telemetry' => [
            'classification' => 'telemetry',
            'sensitivity' => 2,
            'data_types' => [],
        ],
        'SWOCTS.SourceCode' => [
            'classification' => 'source_code',
            'sensitivity' => 3,
            'data_types' => ['source_code'],
        ],
        'SWOCTS.NonSensitive' => [
            'classification' => 'non_sensitive',
            'sensitivity' => 2,
            'data_types' => [],
        ],
    ],

    'page_size' => (int) env('OPENMETADATA_PAGE_SIZE', 100),

    'max_pages' => (int) env('OPENMETADATA_MAX_PAGES', 50),

    'stale_after_days' => (int) env('OPENMETADATA_STALE_AFTER_DAYS', 7),

    // Consolidate catalog inventory (database services, databases, schemas,
    // pipelines, dashboards, topics, ML models, domains, glossaries) in
    // addition to per-service table governance evidence.
    'collect_inventory' => (bool) env('OPENMETADATA_COLLECT_INVENTORY', true),
];
