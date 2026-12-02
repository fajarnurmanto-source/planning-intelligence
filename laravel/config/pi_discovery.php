<?php
return [
    // No unattended egress or document quarantine until separately enabled.
    'enabled'=>env('PI_DISCOVERY_ENABLED',false),
    'scheduled'=>env('PI_DISCOVERY_SCHEDULED',false),
];
