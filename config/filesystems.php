<?php

use Composer\CaBundle\CaBundle;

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

    'legacy_public_fallback' => env('FILESYSTEM_LEGACY_PUBLIC_FALLBACK', true),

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
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
            'http' => [
                'verify' => env('AWS_CA_BUNDLE', class_exists(CaBundle::class) ? CaBundle::getSystemCaRootBundlePath() : true),
            ],
        ],

        'b2' => [
            'driver' => 's3',
            'key' => env('B2_APPLICATION_KEY_ID', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('B2_APPLICATION_KEY', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('B2_REGION', env('AWS_DEFAULT_REGION', 'us-west-004')),
            'bucket' => env('B2_BUCKET', env('AWS_BUCKET')),
            'url' => env('B2_URL', env('AWS_URL')),
            'endpoint' => env('B2_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('B2_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
            'http' => [
                'verify' => env('B2_CA_BUNDLE', env('AWS_CA_BUNDLE', class_exists(CaBundle::class) ? CaBundle::getSystemCaRootBundlePath() : true)),
            ],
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
