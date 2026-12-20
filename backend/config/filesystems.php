<?php

/*
|--------------------------------------------------------------------------
| File storage disks
|--------------------------------------------------------------------------
|
| The `private` and `public` disks are env-switchable between local
| disk (default, unchanged behaviour) and any S3-compatible store:
|
|   PRIVATE_DISK_DRIVER=local|s3   (default local)
|   PUBLIC_DISK_DRIVER=local|s3    (default local)
|
| On S3 both disks share the AWS_* bucket/credentials and are
| separated by key prefix (private/ and public/, overridable via
| PRIVATE_DISK_PREFIX / PUBLIC_DISK_PREFIX) and visibility. Private
| files still have no public URL and are only served through the
| authenticated download endpoints (Storage::disk('private')).
|
| Enabling s3 requires migrating existing files into the bucket
| under the same relative
| paths (private/<path>, public/<path>) before flipping the driver.
| An unrecognised driver value falls back to local rather than
| breaking every upload at runtime.
*/

$diskDriver = static function (string $envKey): string {
    $driver = strtolower(trim((string) env($envKey, 'local')));

    return in_array($driver, ['local', 's3'], true) ? $driver : 'local';
};

$privateDriver = $diskDriver('PRIVATE_DISK_DRIVER');
$publicDriver = $diskDriver('PUBLIC_DISK_DRIVER');
$privatePrefix = trim((string) env('PRIVATE_DISK_PREFIX', 'private'), '/');
$publicPrefix = trim((string) env('PUBLIC_DISK_PREFIX', 'public'), '/');

$s3 = [
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('AWS_BUCKET'),
    'endpoint' => env('AWS_ENDPOINT'),
    'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
];

return [
    'default' => env('FILESYSTEM_DISK', 'local'),
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'throw' => false,
        ],
        // Private documents (children's admissions/portal files). On
        // local disk the root is outside the public disk; on S3 the
        // root is the key prefix. Either way there is no URL: files
        // are only ever served through authenticated download
        // endpoints.
        'private' => [
            'driver' => $privateDriver,
            'root' => $privateDriver === 's3'
                ? $privatePrefix
                : storage_path('app/private'),
            'visibility' => 'private',
            'throw' => false,
            ...$s3,
        ],
        'public' => [
            'driver' => $publicDriver,
            'root' => $publicDriver === 's3'
                ? $publicPrefix
                : storage_path('app/public'),
            // Public URL base. Local: APP_URL/storage symlink. S3:
            // AWS_URL (CDN/public base) + prefix when set, otherwise
            // Flysystem derives the bucket URL.
            'url' => $publicDriver === 's3'
                ? (env('AWS_URL') ? rtrim((string) env('AWS_URL'), '/') . '/' . $publicPrefix : null)
                : env('APP_URL') . '/storage',
            'visibility' => 'public',
            'throw' => false,
            ...$s3,
        ],
        's3' => [
            'driver' => 's3',
            ...$s3,
            'url' => env('AWS_URL'),
            'throw' => false,
        ],
    ],
    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
];
