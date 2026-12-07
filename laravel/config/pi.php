<?php

return [
    'document_evidence'=>[
        'enabled'=>env('PI_DOCUMENT_EVIDENCE_ENABLED',false),
        // No implicit production quota; owner must approve the actual policy.
        'archive_quota_bytes'=>env('PI_DOCUMENT_EVIDENCE_ARCHIVE_QUOTA_BYTES'),
        // An explicitly configured local disk can target approved independent media.
        // A different disk name alone is NOT evidence of physical DR or encryption.
        'backup_disk'=>env('PI_DOCUMENT_EVIDENCE_BACKUP_DISK','local'),
        'backup_quota_bytes'=>env('PI_DOCUMENT_EVIDENCE_BACKUP_QUOTA_BYTES'),
        'warning_percent'=>env('PI_DOCUMENT_EVIDENCE_WARNING_PERCENT'),
        // Explicit owner pilot only. No implicit worker or tenant selection.
        'sparse_scheduled'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_SCHEDULED',false),
        'sparse_worker_approved'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_WORKER_APPROVED',false),
        'sparse_tenant'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_TENANT'),
        'sparse_anchor'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_ANCHOR'),
        'sparse_anchors'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_ANCHORS'),
        'sparse_auto_admit'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_AUTO_ADMIT',false),
        // Same approved sparse tenant/worker; only already retained physical windows.
        'native_window_visual_enabled'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_VISUAL_ENABLED',false),
        'native_window_scheduled'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_SCHEDULED',false),
        'native_window_worker_approved'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_WORKER_APPROVED',false),
        'native_window_tenant'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_TENANT'),
        'native_window_prefix'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_PREFIX'),
        'native_window_auto_admit'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_AUTO_ADMIT',false),
        // Optional explicit large-document strategy. Null preserves full-read-first.
        'native_window_first_threshold'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_FIRST_THRESHOLD'),
        'qualification_scheduled'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_SCHEDULED',false),
        'qualification_worker_approved'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_WORKER_APPROVED',false),
        // Reuse the approved qualification scanner and exact tenant; no default activation.
        'scan_renewal_enabled'=>env('PI_DOCUMENT_EVIDENCE_SCAN_RENEWAL_ENABLED',false),
        'qualification_tenant'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_TENANT'),
        // Explicit approved seed scope, disabled by default. Latest verified receipt only.
        'retention_auto_admit'=>env('PI_DOCUMENT_EVIDENCE_RETENTION_AUTO_ADMIT',false),
        'retention_seeds'=>env('PI_DOCUMENT_EVIDENCE_RETENTION_SEEDS'),
        // Derived routing cache: no admission or authoritative evidence.
        'archive_index_enabled'=>env('PI_DOCUMENT_EVIDENCE_ARCHIVE_INDEX_ENABLED',false),
        // Bounded hash-linked historical catch-up using the same approved seeds.
        'retention_history_enabled'=>env('PI_DOCUMENT_EVIDENCE_RETENTION_HISTORY_ENABLED',false),
        'qualification_workers'=>[
            'scanner'=>['path'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_SCANNER'),'sha256'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_SCANNER_SHA256')],
            'pdfinfo'=>['path'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_PDFINFO'),'sha256'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_PDFINFO_SHA256')],
            'extractor'=>['path'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_EXTRACTOR'),'sha256'=>env('PI_DOCUMENT_EVIDENCE_QUALIFICATION_EXTRACTOR_SHA256')],
        ],
        'native_window_extractor'=>['path'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_EXTRACTOR'),
            'sha256'=>env('PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_EXTRACTOR_SHA256')],
        'sparse_budget'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_BUDGET',1),
        'sparse_workers'=>[
            'pdftoppm'=>['path'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_RENDERER'),'sha256'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_RENDERER_SHA256')],
            'tesseract'=>['path'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_TESSERACT'),'sha256'=>env('PI_DOCUMENT_EVIDENCE_SPARSE_TESSERACT_SHA256')],
        ],
    ],
    'tenant_id' => env('PI_TENANT_ID', 'ID-DIY-YOG'),
    'legacy_users_path' => env('PI_LEGACY_USERS_PATH'),
    'normative_root' => [
        'registry_path' => resource_path('pi/normative-root-r70l.json'),
    ],
    'planning_node' => [
        'registry_path' => resource_path('pi/official-planning-node-r70k.json'),
    ],
    'planning_lineage' => [
        'registry_path' => resource_path('pi/official-planning-lineage-r70j.json'),
    ],
    // R107: explicit source-only in-place rollout enables read-only annex
    // only when the owner R104 isolated archive is present in the SAME
    // Windows user profile. R105 verifies all byte/receipt pins per request.
    // Environment settings may explicitly disable this without modifying code.
    'native_annex' => [
        'enabled' => env('PI_R106_NATIVE_ANNEX_ENABLED',
            PHP_OS_FAMILY === 'Windows'
            && is_dir((string) (getenv('LOCALAPPDATA') ?: '').DIRECTORY_SEPARATOR
                .'PlanningIntelligence'.DIRECTORY_SEPARATOR.'R104_BPK_PDF_QUARANTINE')),
        'quarantine_root' => env('PI_R106_QUARANTINE_ROOT',
            (getenv('LOCALAPPDATA') ?: '').DIRECTORY_SEPARATOR
            .'PlanningIntelligence'.DIRECTORY_SEPARATOR.'R104_BPK_PDF_QUARANTINE'),
    ],
    'official_sources' => [
        'registry_path' => resource_path('pi/official-source-metadata-r100.json'),
    ],
    'development_case' => [
        'registry_path' => resource_path('pi/development-case-r85.json'),
    ],
    'regulatory_backbone' => [
        'registry_path' => resource_path('pi/regulatory-backbone-lifecycle-r86.json'),
        'catalogue_path' => resource_path('pi/regulatory-backbone-catalogue-r86.csv'),
        'catalogue_sha256' => 'BB90F07F6387589EBAC3960B899709C4758D76B6707CB72E542480FD1BA17C5B',
    ],
    'regulatory_auto_ancestry' => [
        // Local pilot: only pinned JDIH BPK sources; file cache needs no migration.
        'enabled' => env('PI_REGULATORY_AUTO_ANCESTRY_ENABLED', true),
        'cache_store' => env('PI_REGULATORY_ANCESTRY_CACHE_STORE', 'file'),
    ],
    'regulatory_discovery' => [
        // Only this reviewed official host is supported. User input cannot control the URL.
        'jdih_bpk_enabled' => env('PI_JDIH_BPK_SEARCH_ENABLED', true),
    ],
    // Admin can globally disable R89. Cloud requests additionally require
    // tenant-scoped credentials, exact preview approval and explicit consent.
    'semantic_cloud' => [
        'enabled' => env('PI_R89_CLOUD_ENABLED', false),
    ],
    'regulatory' => [
        'ledger_path' => env('PI_REGULATORY_LEDGER_PATH'),
        'scope_path' => env('PI_REGULATORY_SCOPE_PATH'),
        // Opt-in local QA snapshots: disabled until both paths are set.
        'pdf_root' => env('PI_REGULATORY_PDF_ROOT'),
        'pdf_manifest_path' => env('PI_REGULATORY_PDF_MANIFEST_PATH'),
    ],
];
