<?php

return [
    /*
     * The string-backed enum that lists every place in your product that takes images.
     * It implements Shabrani\ImageEngine\Contracts\Purpose.
     */
    'purposes' => null,

    'table' => 'media',

    /*
     * Replaces every purpose's disk when set, so local development and browser tests need no
     * bucket. Leave it empty in production.
     */
    'disk' => env('IMAGE_ENGINE_DISK'),

    /*
     * How browsers send bytes:
     * - auto: straight to S3 with signed URLs when the purpose's disk is S3, otherwise through Laravel;
     * - proxy: always through Laravel (local development without S3 CORS).
     */
    'upload_target' => env('IMAGE_ENGINE_UPLOAD_TARGET', 'auto'),

    /* Where the proxy target keeps parts until the upload completes. */
    'parts_disk' => 'local',

    /* S3 needs every multipart part except the last to be at least 5 MiB. */
    'part_size' => 5 * 1024 * 1024,

    /* Bytes the browser sends with the start call so Laravel can check magic bytes. */
    'header_bytes' => 4096,

    'signed_url_minutes' => 15,

    /* Long enough for a background upload over a weak connection to finish. */
    'token_minutes' => 360,

    /* `media:prune` deletes uploads that are still pending or unclaimed after this long. */
    'unclaimed_hours' => 24,

    /* Stamped on variants declared with `watermark: true`, after resizing. */
    'watermark' => [
        'path' => null,
        'position' => 'bottom-right',
        'offset' => 20,
    ],

    /*
     * Session routes start, read and cancel uploads as the signed-in user. Token routes carry
     * no session or CSRF token, so a service worker can finish an upload after the page closes.
     * Set a group to null to register its route file yourself.
     */
    'routes' => [
        'session' => [
            'prefix' => 'api/media',
            'middleware' => ['web', 'auth'],
        ],
        'token' => [
            'prefix' => 'api/media-uploads',
            'middleware' => ['throttle:600,1'],
        ],
    ],
];
