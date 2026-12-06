<?php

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

        /*
         * The photo pipeline's private disks (config/photos.php). Never
         * served: no `url`, no `serve`. Their roots can be moved outside the
         * release folder on a host that deploys into a new folder each time,
         * so the photographs survive a deploy. `throw` is on: a failed write
         * must be an error, never a silent false.
         *
         * originals: every source photograph exactly as uploaded. Nothing in
         * the application deletes or overwrites a file here (D-039).
         */
        'originals' => [
            'driver' => 'local',
            'root' => env('PHOTOS_ORIGINALS_ROOT', storage_path('app/photo-originals')),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        // The generated WebP sizes; regenerable from the originals.
        'derivatives' => [
            'driver' => 'local',
            'root' => env('PHOTOS_DERIVATIVES_ROOT', storage_path('app/photo-derivatives')),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        // Scratch space for the pipeline, emptied by photos:clean-temp.
        'photo-temp' => [
            'driver' => 'local',
            'root' => env('PHOTOS_TEMP_ROOT', storage_path('app/photo-temp')),
            'visibility' => 'private',
            'throw' => true,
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
            'throw' => false,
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
