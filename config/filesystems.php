<?php

declare(strict_types=1);

use App\Services\Database\DatabaseExportStorage;

$s3Config = [
    'driver' => 's3',
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('AWS_BUCKET'),
    'url' => env('AWS_URL'),
    'endpoint' => env('AWS_ENDPOINT'),
    'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
    'throw' => false,
    'report' => false,
];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Local development works without a bucket; staging and production keep
        // the object store unless they opt out.
        'avatars' => env('SAKALA_AVATAR_STORAGE', 's3') === 'local'
            ? [
                'driver' => 'local',
                'root' => storage_path('app/public'),
                'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
                'visibility' => 'public',
                'throw' => false,
                'report' => false,
            ]
            : [...$s3Config],

        's3' => $s3Config,

        // Files of "Unduh isi database" (docs/DATABASE.md, "Ekspor isi
        // database"): a private bucket on the object storage of the database
        // node, with a key limited to it. Reached at the public endpoint, so
        // the URLs it signs work both for the node and for the browser. The
        // SDK must not add a checksum header to the presigned PUT: the agent
        // sends only `Host`. Short timeouts, because platform:health reads it.
        DatabaseExportStorage::DISK => [
            'driver' => 's3',
            'key' => env('SAKALA_DATABASE_EXPORTS_ACCESS_KEY_ID'),
            'secret' => env('SAKALA_DATABASE_EXPORTS_SECRET_ACCESS_KEY'),
            'region' => env('SAKALA_DATABASE_EXPORTS_REGION') ?: DatabaseExportStorage::DEFAULT_REGION,
            'bucket' => DatabaseExportStorage::BUCKET,
            'endpoint' => env('SAKALA_DATABASE_EXPORTS_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'retries' => 0,
            'http' => ['connect_timeout' => 3, 'timeout' => 8],
            'throw' => true,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
