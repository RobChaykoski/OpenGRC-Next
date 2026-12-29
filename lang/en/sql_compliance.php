<?php

return [
    'navigation' => 'SQL compliance',
    'title' => 'SQL compliance',
    'description' => 'Review database metadata discovered by OpenMetadata. OpenGRC records the compliance decision; it never connects to, queries or manages SQL databases.',

    'callout' => [
        'title' => 'Compliance review, not database management',
        'body' => 'No SQL credentials, table names, rows or sample values are shown here. OpenMetadata supplies counts and classification tags; suggestions are proposals for a reviewer. Regulatory regimes, ownership and business criticality are never inferred and are completed on the data asset after acceptance.',
    ],

    'links' => [
        'assets' => 'Data assets',
        'posture' => 'Data posture',
    ],

    'stats' => [
        'databases' => 'SQL databases',
        'databases_detail' => ':pending need review · :accepted accepted',
        'needs_review' => 'Needs review',
        'needs_review_detail' => ':dismissed dismissed',
        'accepted' => 'Accepted',
        'accepted_detail' => 'Linked to the data asset register',
        'classification' => 'Catalog classification',
        'classification_detail' => ':classified of :total tables classified · :sensitive sensitive',
        'classification_unknown' => 'No catalog tables counted yet',
    ],

    'filters' => [
        'search_label' => 'Search databases',
        'search_placeholder' => 'Database, service or classification',
        'status_label' => 'Filter by review state',
        'all' => 'All databases',
        'pending' => 'Needs review',
        'accepted' => 'Accepted',
        'dismissed' => 'Dismissed',
        'stale' => 'Stale catalog data',
        'last_collected' => 'Last collected :time',
        'never_collected' => 'No catalog collection yet',
        'showing' => 'Showing :shown of :total',
    ],

    'actions' => [
        'accept' => 'Accept suggestion',
        'dismiss' => 'Dismiss',
        'accept_selected' => 'Accept selected (:count)',
        'select_all_pending' => 'Select all pending',
        'clear_selection' => 'Clear selection',
        'open_asset' => 'Open data asset',
        'collect_catalog' => 'Run OpenMetadata collection',
        'export_csv' => 'Export review CSV',
        'collect_locked' => 'Collection requires admin MFA: :reason',
        'confirm_accept_selected' => 'Accept the selected OpenMetadata suggestions and add them to the data asset register? You can edit each data asset afterwards.',
        'confirm_dismiss' => 'Dismiss this suggestion? It stays out of the data asset register.',
    ],

    'table' => [
        'database' => 'Database and service',
        'metadata' => 'Catalog metadata',
        'metadata_detail' => ':schemas schemas · :tables tables · :columns columns',
        'coverage' => 'Catalog coverage',
        'owner_coverage' => ':owned of :total owned (:percent%)',
        'classification_coverage' => ':classified of :total classified (:percent%)',
        'coverage_unknown' => 'Coverage not counted',
        'suggestion' => 'Compliance suggestion',
        'review' => 'Review',
        'actions' => 'Actions',
        'selected' => 'Select :database for bulk review',
        'stale' => 'Stale',
        'catalog_owner' => 'Catalog owner: :owners',
        'suggested_owner' => 'Suggested owner: :owner',
    ],

    'suggestion' => [
        'classification' => 'Classification',
        'sensitivity' => 'Sensitivity',
        'data_types' => 'Data types',
        'rationale' => 'Why this is suggested',
        'confidence' => 'Evidence',
        'confidence_high' => 'Every table classified',
        'confidence_partial' => 'Partial classification',
        'confidence_none' => 'No classification suggestion',
        'not_suggested' => 'Reviewer to confirm',
        'regimes_note' => 'Regimes and criticality are not inferred.',
    ],

    'suggestions' => [
        'tag_rationale' => ':tag on :count table(s)',
        'mapped_rationale' => ':code on :count table(s)',
        'unclassified' => 'No catalog classification tag found; choose the classification during review.',
    ],

    'review' => [
        'pending' => 'Needs review',
        'accepted' => 'Accepted',
        'dismissed' => 'Dismissed',
        'reviewed_by' => 'Reviewed by :reviewer · :time',
        'updated_since_review' => 'Catalog updated after review',
    ],

    'empty' => [
        'title' => 'No SQL databases discovered yet',
        'description' => 'Configure the OpenMetadata source and run a collection. Database metadata will appear here for review; OpenGRC does not add database management or SQL credentials.',
    ],

    'notifications' => [
        'accepted' => 'SQL database added to the data asset register',
        'already_accepted' => 'SQL database already accepted',
        'dismissed' => 'Suggestion dismissed',
        'collected' => 'OpenMetadata collection completed',
        'collection_failed' => 'OpenMetadata collection did not complete successfully',
        'no_catalog_source' => 'No enabled OpenMetadata evidence source is configured',
        'select_first' => 'Select at least one database first',
        'none_accepted' => 'No selected database was available to accept',
        'selected_accepted' => 'Accepted :count SQL database suggestion(s)',
        'selected_body' => 'Open Data assets to complete owners, regulatory regimes and criticality.',
        'selected_skipped' => ':count selected item(s) were stale and skipped. Refresh the page and try again.',
    ],

    'errors' => [
        'not_found' => 'That SQL database is no longer in the latest catalog evidence.',
        'already_accepted' => 'That database is already accepted; edit the linked data asset instead.',
    ],

    'asset_description' => 'Discovered in OpenMetadata: database :database on :service (:schemas schemas, :tables tables, :columns columns). Metadata only — OpenGRC does not connect to or manage this SQL database.',
];
