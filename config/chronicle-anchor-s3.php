<?php

declare(strict_types=1);

return [
    // Region used by the default S3Client binding. Per-provider config in
    // chronicle.anchoring.providers overrides bucket/mode/retention, not this.
    'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),

    // Seconds to wait for a connection to S3, and for a whole S3 request.
    // Without them an S3 call that hangs blocks its caller with no limit: a
    // queue worker anchoring a checkpoint, chronicle:verify --anchors, or
    // chronicle:doctor in a deploy script. The SDK retries a failed call, so a
    // call can take a few times the timeout. Decimals are fine; 0 turns a
    // timeout off; an empty value means the default.
    'connect_timeout' => env('CHRONICLE_S3_ANCHOR_CONNECT_TIMEOUT', 2),

    'timeout' => env('CHRONICLE_S3_ANCHOR_TIMEOUT', 5),
];
