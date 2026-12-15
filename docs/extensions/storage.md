# Storage Extension

DB-agnostic filesystem and object storage abstraction (`ON\Storage`) backed by named disks, `PathRegistry`-contained local storage, dynamic disk resolvers, and an optional Flysystem v3 adapter.

## Installation & Configuration

Register `ON\Storage\StorageExtension` with your application (before extensions that trigger container resolution):

```php
use ON\Storage\StorageExtension;

$app->install(StorageExtension::class, [
    'default' => 'local',
    'disks' => [
        'local' => [
            'driver' => 'local',
            'path' => 'var',
            'subpath' => 'storage',
            'baseUrl' => '/uploads',
        ],
        'public' => [
            'driver' => 'local',
            'path' => 'public',
            'subpath' => 'media',
            'baseUrl' => '/media',
            'directoryPermissions' => 0755,
            'filePermissions' => 0644,
        ],
    ],
]);
```

If `StorageExtension` is installed with no configured disks, it registers a default `'local'` disk rooted at `$paths->get('var')->append('storage')`.

You can also configure disks in config listeners via `ON\Storage\StorageConfig` (including programmatic driver instances, closures, or container service IDs without breaking config caching):

```php
use ON\Config\Init\Event\ConfigConfigureEvent;
use ON\Storage\StorageConfig;

$config = $event->config->get(StorageConfig::class);
$config->addLocalDisk('assets', path: 'var', subpath: 'assets', baseUrl: '/assets');
$config->setDefault('assets');
```

## Using `StorageManager` and `StorageDriverInterface`

`StorageManager` implements `StorageDriverInterface` and forwards direct calls to the default disk:

```php
use ON\Storage\StorageManager;

/** @var StorageManager $storage */
$storage = $container->get(StorageManager::class);

// Default disk operations
$storage->put('docs/hello.txt', 'Hello World');
$contents = $storage->get('docs/hello.txt');
$stream = $storage->readStream('docs/hello.txt');
$mime = $storage->mimeType('docs/hello.txt');
$size = $storage->size('docs/hello.txt');
$url = $storage->url('docs/hello.txt');

// Named disk operations
$public = $storage->disk('public');
$public->putStream('banners/hero.png', $resourceOrPsr7Stream);
$public->copy('banners/hero.png', 'banners/hero-copy.png');
$public->move('banners/hero-copy.png', 'archive/hero.png');

// Directory management & listings (returns iterable<StorageEntry>)
$public->createDirectory('exports');
foreach ($public->listContents('archive', recursive: true) as $entry) {
    // $entry->path, $entry->isDirectory, $entry->size, $entry->lastModified
}
$public->delete('archive/hero.png');
$public->deleteDirectory('exports');
```

`StorageDriverInterface` is aliased to `StorageManager` in the DI container.

## Local Storage & Path Safety

`ON\Storage\Driver\LocalStorageDriver` resolves keys against an `ON\FS\DirectoryPathInterface` root (or `LocalStorageDriver::fromPathRegistry($paths, $path, $subpath)`):

- Writes stage via a temporary file inside the target directory and atomically rename into place.
- `StorageKey::normalize()` rejects empty keys, leading/trailing slashes, `.` / `..` segments, backslashes, drive/scheme prefixes (`C:\`, `file://`), control/null bytes, colons (NTFS ADS), and trailing dots/spaces.
- `LocalStorageDriver::assertContainedInRoot()` and `realpath()` verification reject symbolic links pointing outside the configured root directory.
- `LocalStorageDriver::resolvePath($key)` validates containment and returns the normalized absolute path within the disk root for trusted local integrations (such as image processing or direct streaming).

## Dynamic Disk Resolvers

For multi-tenant or lazily resolved disks, register a resolver callable or container service class name on `StorageConfig` (`setDiskResolver(...)`) or `StorageManager` (`addDiskResolver(...)`):

```php
$storage->addDiskResolver(static function (string $name, StorageManager $manager): ?array {
    if (! str_starts_with($name, 'tenant:')) {
        return null;
    }

    $tenantId = substr($name, strlen('tenant:'));

    return [
        'driver' => 'local',
        'path' => 'var',
        'subpath' => 'tenants/' . $tenantId,
    ];
});

$storage->disk('tenant:42')->put('contract.pdf', $bytes);
```

Resolvers return either a disk definition array, a `StorageDriverInterface`, a container service ID string, or `null` to pass to the next resolver. Unknown disks throw `ON\Storage\Exception\DiskNotConfiguredException`.

## Optional Flysystem Driver (`league/flysystem`)

`ON\Storage\Driver\FlysystemStorageDriver` adapts any Flysystem v3 `League\Flysystem\FilesystemOperator` or `League\Flysystem\FilesystemAdapter` (S3, GCS, Azure, SFTP, in-memory, etc.) without adding a required runtime dependency:

```bash
composer require league/flysystem league/flysystem-aws-s3-v3
```

```php
$storageConfig->addFlysystemDisk(
    name: 's3',
    adapterOrFilesystem: $s3Adapter,
    config: ['visibility' => 'public'],
    baseUrl: 'https://cdn.example.test',
);
```

You can also pass `'driver' => 'flysystem'` in array configuration with `'filesystem'` or `'adapter'` set to a service ID, class name, or callable. Calling `FlysystemStorageDriver` without `league/flysystem` installed throws `StorageException` with installation instructions.

## DB-Agnostic Upload Staging (`UploadedFileStager`)

`ON\Storage\UploadedFileStager` provides reusable PSR-7 `UploadedFileInterface` validation, content-sniffed MIME checking, optional checksum/image-dimension extraction, safe unique key generation, and atomic disk streaming — completely decoupled from `ON\Data` or database behaviors so custom controllers, REST actions, or standalone `Behavior` implementations can use it directly:

```php
use ON\Storage\Exception\UploadValidationException;
use ON\Storage\StagedUpload;
use ON\Storage\UploadedFileStager;

/** @var UploadedFileStager $stager */
$stager = $container->get(UploadedFileStager::class);

try {
    /** @var StagedUpload $staged */
    $staged = $stager->stage($uploadedFile, [
        'disk' => 'assets',                 // nullable; defaults to default disk
        'directory' => 'docs/{Y}/{m}',      // optional template: {Y}, {m}, {d}, {H}
        'maxSize' => 5 * 1024 * 1024,       // bytes (enforced on stream even if getSize() is null)
        'allowedMimeTypes' => ['image/*'],  // checked via finfo content inspection
        'allowedExtensions' => ['jpg', 'png', 'webp'],
        'preserveExtension' => true,
        'computeChecksum' => true,
        'checksumAlgo' => 'sha256',
        'readDimensions' => true,           // width/height for images when requested
    ]);
} catch (UploadValidationException $e) {
    // Handle invalid upload error code, size limit, MIME type, or extension
}

// $staged->disk, $staged->key, $staged->filename, $staged->mimeType,
// $staged->size, $staged->title, $staged->uploadedAt,
// $staged->extension, $staged->checksum, $staged->width, $staged->height
// $staged->metadata() returns all fields as an associative array.

// Best-effort rollback cleanup (swallows I/O exceptions):
$stager->deleteSilently($staged->disk, $staged->key);
```

## Exceptions

All storage exceptions implement `ON\Storage\Exception\StorageExceptionInterface`:

| Exception | Cause |
| --- | --- |
| `InvalidStorageKeyException` | Unsafe/traversal key, invalid directory, or deleting root directory `""` |
| `FileNotFoundException` | Reading, copying, moving, or stat-ing a missing key |
| `DiskNotConfiguredException` | Requesting an unregistered or unresolvable disk name |
| `UploadValidationException` | Failed PSR-7 upload validation (`UPLOAD_ERR_*`, max size, MIME type, or extension) |
| `StorageException` | I/O failure, invalid driver configuration, or missing `league/flysystem` |

For declarative collection uploads tied to database writes, rollbacks, and post-commit cleanup, see [Collection policies and behaviors — FileUpload](../collection-policies.md#file-uploads-fileupload).
