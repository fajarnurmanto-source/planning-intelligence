<?php
return [
    // No unattended egress or document quarantine until separately enabled.
    'enabled'=>env('PI_DISCOVERY_ENABLED',false),
    'scheduled'=>env('PI_DISCOVERY_SCHEDULED',false),
    // Scheduled acquisition of bytes requires separate explicit configuration.
    'scheduled_quarantine'=>env('PI_DISCOVERY_SCHEDULED_QUARANTINE',false),
];
