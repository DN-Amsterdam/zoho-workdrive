<?php

declare(strict_types=1);

namespace Joytekmotion\Zoho\Workdrive;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Joytekmotion\Zoho\Oauth\Contracts\Client;
use Joytekmotion\Zoho\Workdrive\Enums\ErrorCode;
use Joytekmotion\Zoho\Workdrive\Enums\ResourceStatus;
use Joytekmotion\Zoho\Workdrive\Enums\ResourceType;
use Joytekmotion\Zoho\Workdrive\Enums\Role;
use Joytekmotion\Zoho\Workdrive\Enums\SharedType;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\PathNormalizer;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use League\Flysystem\WhitespacePathNormalizer;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use League\MimeTypeDetection\MimeTypeDetector;
use Psr\Http\Message\StreamInterface;
use Throwable;

use function count;
use function is_array;
use function is_resource;
use function is_scalar;
use function is_string;
use function strlen;

/**
 * Flysystem adapter for Zoho WorkDrive.
 *
 * Paths work like S3 keys: "reports/2024/summary.pdf" is relative to the configured root folder.
 * Every path segment is resolved by name. Missing parent folders are created on write.
 */
class WorkDriveAdapter implements FilesystemAdapter
{
    /** Files larger than this are sent to the stream upload endpoint. Zoho's multipart limit is 250 MB. */
    public const MULTIPART_UPLOAD_LIMIT = 250_000_000;

    /** Maximum page size of the folder listing endpoint. */
    public const PAGE_LIMIT = 50;

    protected Client $client;
    protected string $rootFolderId;
    protected string $baseUrl = 'https://www.zohoapis.com/workdrive';
    protected string $downloadBaseUrl = 'https://download.zoho.com';
    protected string $uploadBaseUrl = 'https://upload.zoho.com';
    protected int $transferTimeout = 600;
    protected PathNormalizer $pathNormalizer;
    protected MimeTypeDetector $mimeTypeDetector;

    /**
     * @param string $rootFolderId the WorkDrive folder (for example a team folder) that acts as the root of the disk
     */
    public function __construct(
        Client $client,
        string $rootFolderId,
        ?string $baseUrl = null,
        ?string $downloadBaseUrl = null,
        ?string $uploadBaseUrl = null
    ) {
        if (!self::isResourceId($rootFolderId)) {
            throw new InvalidArgumentException(
                'Invalid WorkDrive root folder id: ' . self::quote($rootFolderId)
            );
        }

        $this->client = $client;
        $this->rootFolderId = $rootFolderId;
        if ($baseUrl) {
            $this->baseUrl = rtrim($baseUrl, '/');
        }
        if ($downloadBaseUrl) {
            $this->downloadBaseUrl = rtrim($downloadBaseUrl, '/');
        }
        if ($uploadBaseUrl) {
            $this->uploadBaseUrl = rtrim($uploadBaseUrl, '/');
        }
        $this->pathNormalizer = new WhitespacePathNormalizer();
        $this->mimeTypeDetector = new FinfoMimeTypeDetector();
    }

    /**
     * Build an adapter from Laravel filesystem disk configuration.
     *
     * @param array{client_id: string, client_secret: string, refresh_token: string, root_folder_id: string, oauth_base_url?: string, base_url?: string|null, download_base_url?: string|null, upload_base_url?: string|null} $config
     */
    public static function fromConfig(array $config): static
    {
        $oauthBaseUrl = rtrim($config['oauth_base_url'] ?? 'https://accounts.zoho.com', '/');

        return new static(
            new CachedSelfClient(
                $oauthBaseUrl,
                $config['client_id'],
                $config['client_secret'],
                $config['refresh_token']
            ),
            $config['root_folder_id'],
            $config['base_url'] ?? null,
            $config['download_base_url'] ?? null,
            $config['upload_base_url'] ?? null
        );
    }

    /**
     * Timeout in seconds for uploads and downloads. Use 0 to disable the timeout.
     */
    public function setTransferTimeout(int $seconds): static
    {
        $this->transferTimeout = max(0, $seconds);

        return $this;
    }

    // ---------------------------------------------------------------------------------------------
    // Flysystem API
    // ---------------------------------------------------------------------------------------------

    public function fileExists(string $path): bool
    {
        return $this->guard(function () use ($path) {
            $entry = $this->resolve($path);

            return $entry !== null && !$entry['is_folder'];
        }, UnableToCheckExistence::class);
    }

    public function directoryExists(string $path): bool
    {
        return $this->guard(function () use ($path) {
            $entry = $this->resolve($path);

            return $entry !== null && $entry['is_folder'];
        }, UnableToCheckExistence::class);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->writeData($path, $contents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->writeData($path, $contents, $config);
    }

    public function read(string $path): string
    {
        return $this->guard(function () use ($path) {
            $stream = $this->getDownloadStream($this->fileEntry($path, UnableToReadFile::class)['id']);
            try {
                return $stream->getContents();
            } finally {
                $stream->close();
            }
        }, UnableToReadFile::class);
    }

    public function readStream(string $path)
    {
        return $this->guard(function () use ($path) {
            $stream = $this->getDownloadStream($this->fileEntry($path, UnableToReadFile::class)['id']);
            $resource = $stream->detach();
            if (!is_resource($resource)) {
                throw new UnableToReadFile('Unable to access download stream for ' . $path);
            }

            return $resource;
        }, UnableToReadFile::class);
    }

    public function delete(string $path): void
    {
        $this->guard(function () use ($path) {
            $entry = $this->resolve($path);
            if ($entry === null) {
                return;
            }
            if ($entry['is_folder']) {
                throw new UnableToDeleteFile('Unable to delete ' . $path . ': it is a directory');
            }
            $this->trash($entry['id']);
        }, UnableToDeleteFile::class);
    }

    public function deleteDirectory(string $path): void
    {
        $this->guard(function () use ($path) {
            if ($this->normalize($path) === '') {
                throw new UnableToDeleteDirectory('The root folder cannot be deleted');
            }
            $entry = $this->resolve($path);
            if ($entry === null) {
                return;
            }
            if (!$entry['is_folder']) {
                throw new UnableToDeleteDirectory('Unable to delete ' . $path . ': it is not a directory');
            }
            $this->trash($entry['id']);
        }, UnableToDeleteDirectory::class);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->guard(fn () => $this->ensureDirectory($this->normalize($path)), UnableToCreateDirectory::class);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->guard(function () use ($path, $visibility) {
            if ($visibility !== Visibility::PUBLIC && $visibility !== Visibility::PRIVATE) {
                throw new UnableToSetVisibility('Unsupported visibility: ' . $visibility);
            }
            $entry = $this->resolve($path);
            if ($entry === null) {
                throw new UnableToSetVisibility('Unable to set visibility: ' . $path . ' does not exist');
            }
            $this->applyVisibility($entry['id'], $visibility);
        }, UnableToSetVisibility::class);
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->guard(function () use ($path) {
            $entry = $this->resolve($path);
            if ($entry === null) {
                throw new UnableToRetrieveMetadata('Unable to retrieve visibility: ' . $path . ' does not exist');
            }

            return new FileAttributes(
                $path,
                null,
                $this->isPublic($entry) ? Visibility::PUBLIC : Visibility::PRIVATE
            );
        }, UnableToRetrieveMetadata::class);
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->guard(function () use ($path) {
            $entry = $this->fileEntry($path, UnableToRetrieveMetadata::class);
            $mimeType = $this->detectMimeType($entry['name']);
            if ($mimeType === null) {
                throw new UnableToRetrieveMetadata('Unable to determine the mime type of ' . $path);
            }

            return new FileAttributes($path, null, null, null, $mimeType);
        }, UnableToRetrieveMetadata::class);
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->guard(function () use ($path) {
            $lastModified = $this->toSeconds($this->fileEntry($path, UnableToRetrieveMetadata::class)['attributes']);
            if ($lastModified === null) {
                throw new UnableToRetrieveMetadata('Last modified time is not available for ' . $path);
            }

            return new FileAttributes($path, null, null, $lastModified);
        }, UnableToRetrieveMetadata::class);
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->guard(function () use ($path) {
            $size = $this->toSize($this->fileEntry($path, UnableToRetrieveMetadata::class)['attributes']);
            if ($size === null) {
                throw new UnableToRetrieveMetadata('File size is not available for ' . $path);
            }

            return new FileAttributes($path, $size);
        }, UnableToRetrieveMetadata::class);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        try {
            $path = $this->normalize($path);
            $entry = $this->resolve($path);
            if ($entry === null || !$entry['is_folder']) {
                return;
            }

            // Re-yield without keys: nested generators restart at key 0, which iterator_to_array() would overwrite.
            foreach ($this->listEntries($entry['id'], $path, $deep) as $attributes) {
                yield $attributes;
            }
        } catch (FilesystemException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new UnableToReadFile($exception->getMessage(), 0, $exception);
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->guard(function () use ($source, $destination) {
            $source = $this->normalize($source);
            $destination = $this->normalize($destination);
            $entry = $this->fileEntry($source, UnableToMoveFile::class);
            if ($source === $destination) {
                return;
            }

            [$parentPath, $name] = $this->splitPath($destination);
            $this->assertValidName($name);
            $parentId = $this->ensureDirectory($parentPath);

            $existing = $this->findChild($parentId, $name);
            if ($existing !== null) {
                if ($existing['is_folder']) {
                    throw new UnableToMoveFile('Unable to move to ' . $destination . ': it is a directory');
                }
                $this->trash($existing['id']); // Overwrite, like S3. The old file stays in the trash.
            }

            $sameParent = $parentId === $entry['parent_id'];
            $sameName = $name === $entry['name'];
            if ($sameParent) {
                $this->rename($entry['id'], $name);
            } elseif ($sameName) {
                $this->moveTo($entry['id'], $parentId);
            } elseif ($this->findChild($parentId, $entry['name']) === null) {
                $this->moveTo($entry['id'], $parentId);
                $this->rename($entry['id'], $name);
            } else {
                // The destination folder holds another file with the source name: rename via a temporary name.
                $this->rename($entry['id'], '.flysystem-move-' . bin2hex(random_bytes(8)));
                $this->moveTo($entry['id'], $parentId);
                $this->rename($entry['id'], $name);
            }
        }, UnableToMoveFile::class);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->guard(function () use ($source, $destination, $config) {
            $source = $this->normalize($source);
            $destination = $this->normalize($destination);
            $entry = $this->fileEntry($source, UnableToCopyFile::class);
            if ($source === $destination) {
                return;
            }

            [$parentPath, $name] = $this->splitPath($destination);
            $this->assertValidName($name);
            $parentId = $this->ensureDirectory($parentPath);

            $existing = $this->findChild($parentId, $name);
            if ($existing !== null && $existing['is_folder']) {
                throw new UnableToCopyFile('Unable to copy to ' . $destination . ': it is a directory');
            }

            $visibility = $config->get('visibility');
            if ($visibility === null && $config->get('retain_visibility', true)) {
                $visibility = $this->isPublic($entry) ? Visibility::PUBLIC : Visibility::PRIVATE;
            }

            if ($existing === null && $name === $entry['name'] && $parentId !== $entry['parent_id']) {
                $id = $this->serverCopy($entry['id'], $parentId);
            } else {
                // Copy by streaming the content, so the destination name is exact and existing files are overwritten.
                $stream = $this->getDownloadStream($entry['id']);
                try {
                    $id = $this->uploadFile($parentId, $name, $stream);
                } finally {
                    $stream->close();
                }
            }

            if ($visibility === Visibility::PUBLIC || ($visibility !== null && $existing !== null)) {
                $id ??= $existing['id'] ?? $this->findChild($parentId, $name)['id'] ?? null;
                if ($id === null) {
                    throw new WorkDriveException('The copied file was not found');
                }
                $this->applyVisibility($id, $visibility);
            }
        }, UnableToCopyFile::class);
    }

    // ---------------------------------------------------------------------------------------------
    // Paths
    // ---------------------------------------------------------------------------------------------

    protected static function isResourceId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1;
    }

    /**
     * Quote a value for an error message. Invalid UTF-8 is replaced, so the encoding cannot fail.
     */
    protected static function quote(string $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    protected function normalize(string $path): string
    {
        return $this->pathNormalizer->normalizePath($path);
    }

    /**
     * @return array{0: string, 1: string} the parent path and the name
     */
    protected function splitPath(string $path): array
    {
        if ($path === '') {
            throw new WorkDriveException('The root folder cannot be used as a file');
        }
        $position = strrpos($path, '/');
        if ($position === false) {
            return ['', $path];
        }

        return [substr($path, 0, $position), substr($path, $position + 1)];
    }

    /**
     * Reject names that WorkDrive cannot store or that would break the multipart upload request.
     */
    protected function assertValidName(string $name): string
    {
        if ($name === '' || $name === '.' || $name === '..' || preg_match('/[\p{Cc}\/\\\\]/u', $name) !== 0) {
            throw new WorkDriveException('Invalid file or folder name: ' . self::quote($name));
        }

        return $name;
    }

    /**
     * Resolve a path to an active resource, or null when nothing exists at that path.
     *
     * @return array{id: string, name: string, parent_id: string, is_folder: bool, attributes: array}|null
     */
    protected function resolve(string $path): ?array
    {
        $path = $this->normalize($path);
        $current = [
            'id' => $this->rootFolderId,
            'name' => '',
            'parent_id' => '',
            'is_folder' => true,
            'attributes' => [],
        ];
        if ($path === '') {
            return $current;
        }

        foreach (explode('/', $path) as $name) {
            if (!$current['is_folder']) {
                return null;
            }
            $current = $this->findChild($current['id'], $name);
            if ($current === null) {
                return null;
            }
        }

        return $current;
    }

    /**
     * @param class-string<FilesystemException&Throwable> $exceptionClass
     * @return array{id: string, name: string, parent_id: string, is_folder: bool, attributes: array}
     */
    protected function fileEntry(string $path, string $exceptionClass): array
    {
        $entry = $this->resolve($path);
        if ($entry === null) {
            throw new $exceptionClass('File not found at path: ' . $path);
        }
        if ($entry['is_folder']) {
            throw new $exceptionClass('Path is a directory, not a file: ' . $path);
        }

        return $entry;
    }

    /**
     * Find the folder for a path and create any folders that are missing.
     */
    protected function ensureDirectory(string $path): string
    {
        $folderId = $this->rootFolderId;
        if ($path === '') {
            return $folderId;
        }

        foreach (explode('/', $path) as $name) {
            $child = $this->findChild($folderId, $name);
            if ($child === null) {
                $folderId = $this->createFolder($folderId, $name);
                continue;
            }
            if (!$child['is_folder']) {
                throw new WorkDriveException('A file is in the way of directory ' . $path);
            }
            $folderId = $child['id'];
        }

        return $folderId;
    }

    // ---------------------------------------------------------------------------------------------
    // Folder listing
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array{id: string, name: string, parent_id: string, is_folder: bool, attributes: array}|null
     */
    protected function findChild(string $folderId, string $name): ?array
    {
        foreach ($this->listFolderEntries($folderId) as $entry) {
            if ($entry['name'] === $name) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Yield the active children of a folder, one page of 50 at a time.
     *
     * @return iterable<array{id: string, name: string, parent_id: string, is_folder: bool, attributes: array}>
     */
    protected function listFolderEntries(string $folderId): iterable
    {
        $offset = 0;

        do {
            $response = $this->makeRequest('get', '/api/v1/files/' . rawurlencode($folderId) . '/files', [
                'page[limit]' => self::PAGE_LIMIT,
                'page[offset]' => $offset,
            ]);
            if ($response->status() === 204 || $this->isNotFound($response)) {
                return;
            }
            $this->assertSuccessful($response);

            $items = $response->json('data') ?? [];
            if (!is_array($items)) {
                throw new WorkDriveException('Invalid listing response');
            }

            foreach ($items as $item) {
                if (
                    !is_array($item)
                    || !isset($item['id'])
                    || !is_scalar($item['id'])
                    || !is_array($item['attributes'] ?? null)
                ) {
                    throw new WorkDriveException('Invalid listing entry');
                }
                $attributes = $item['attributes'];
                $status = ResourceStatus::tryFrom((string) ($attributes['status'] ?? ''));
                if ($status?->isInactive()) {
                    continue;
                }

                yield [
                    'id' => (string) $item['id'],
                    'name' => (string) ($attributes['name'] ?? ''),
                    'parent_id' => $folderId,
                    'is_folder' => (bool) ($attributes['is_folder'] ?? false),
                    'attributes' => $attributes,
                ];
            }

            $offset += self::PAGE_LIMIT;
        } while (count($items) === self::PAGE_LIMIT);
    }

    /**
     * @return iterable<StorageAttributes>
     */
    protected function listEntries(string $folderId, string $prefix, bool $deep): iterable
    {
        foreach ($this->listFolderEntries($folderId) as $entry) {
            $path = $prefix === '' ? $entry['name'] : $prefix . '/' . $entry['name'];
            $visibility = ($entry['attributes']['is_published'] ?? false) ? Visibility::PUBLIC : Visibility::PRIVATE;
            $lastModified = $this->toSeconds($entry['attributes']);
            $extraMetadata = ['id' => $entry['id']] + $entry['attributes'];

            if ($entry['is_folder']) {
                yield new DirectoryAttributes($path, $visibility, $lastModified, $extraMetadata);
                if ($deep) {
                    foreach ($this->listEntries($entry['id'], $path, true) as $attributes) {
                        yield $attributes;
                    }
                }
            } else {
                yield new FileAttributes(
                    $path,
                    $this->toSize($entry['attributes']),
                    $visibility,
                    $lastModified,
                    $this->detectMimeType($entry['name']),
                    $extraMetadata
                );
            }
        }
    }

    // ---------------------------------------------------------------------------------------------
    // WorkDrive operations on resource ids
    // ---------------------------------------------------------------------------------------------

    protected function createFolder(string $parentId, string $name): string
    {
        $this->assertValidName($name);
        $response = $this->makeRequest('post', '/api/v1/files', [
            'data' => [
                'attributes' => [
                    'name' => $name,
                    'parent_id' => $parentId,
                ],
                'type' => ResourceType::Files->value,
            ],
        ]);

        if ($response->status() !== 409) {
            $this->assertSuccessful($response);
            $id = $response->json('data.id') ?? $response->json('data.0.id');
            if (is_string($id) && self::isResourceId($id)) {
                return $id;
            }
        }

        // The folder was created concurrently (409), or the response has no id: look it up.
        $folder = $this->findChild($parentId, $name);
        if ($folder === null || !$folder['is_folder']) {
            throw new WorkDriveException($this->getErrorMessage($response->json(), $response->status()));
        }

        return $folder['id'];
    }

    protected function updateAttributes(string $id, array $attributes): void
    {
        $this->assertSuccessful($this->makeRequest('patch', '/api/v1/files/' . rawurlencode($id), [
            'data' => [
                'attributes' => $attributes,
                'type' => ResourceType::Files->value,
            ],
        ]));
    }

    /**
     * Move a resource to the WorkDrive trash.
     */
    protected function trash(string $id): void
    {
        $this->updateAttributes($id, ['status' => ResourceStatus::Trashed->value]);
    }

    protected function rename(string $id, string $name): void
    {
        $this->updateAttributes($id, ['name' => $this->assertValidName($name)]);
    }

    protected function moveTo(string $id, string $parentId): void
    {
        $this->updateAttributes($id, ['parent_id' => $parentId]);
    }

    /**
     * Copy a resource into a folder, keeping its name. Returns the new id when the response contains it.
     */
    protected function serverCopy(string $id, string $parentId): ?string
    {
        $response = $this->assertSuccessful(
            $this->makeRequest('post', '/api/v1/files/' . rawurlencode($parentId) . '/copy', [
                'data' => [
                    'attributes' => [
                        'resource_id' => $id,
                    ],
                    'type' => ResourceType::Files->value,
                ],
            ])
        );
        $newId = $response->json('data.0.id') ?? $response->json('data.id');

        return is_string($newId) && self::isResourceId($newId) ? $newId : null;
    }

    // ---------------------------------------------------------------------------------------------
    // Uploads and downloads
    // ---------------------------------------------------------------------------------------------

    protected function writeData(string $path, $contents, Config $config): void
    {
        $this->guard(function () use ($path, $contents, $config) {
            [$parentPath, $name] = $this->splitPath($this->normalize($path));
            $this->assertValidName($name);
            $parentId = $this->ensureDirectory($parentPath);

            $existing = $this->findChild($parentId, $name);
            if ($existing !== null && $existing['is_folder']) {
                throw new UnableToWriteFile('Unable to write ' . $path . ': it is a directory');
            }

            $id = $this->uploadFile($parentId, $name, $contents);

            $visibility = $config->get('visibility');
            if ($visibility !== null) {
                $id ??= $existing['id'] ?? $this->findChild($parentId, $name)['id'] ?? null;
                if ($id === null) {
                    throw new WorkDriveException('The uploaded file was not found');
                }
                $this->applyVisibility($id, $visibility);
            }
        }, UnableToWriteFile::class);
    }

    /**
     * Upload a file, replacing an existing file with the same name. Returns the id when the response contains it.
     *
     * @param string|resource|StreamInterface $contents
     */
    protected function uploadFile(string $parentId, string $name, $contents): ?string
    {
        [$stream, $size, $release] = $this->prepareUploadStream($contents);
        try {
            $response = $size > $this->multipartUploadLimit()
                ? $this->streamUpload($parentId, $name, $stream)
                : $this->multipartUpload($parentId, $name, $stream);
            $this->assertSuccessful($response);
        } finally {
            $release();
        }

        $id = $response->json('data.0.attributes.resource_id') ?? $response->json('data.attributes.resource_id');

        return is_string($id) && self::isResourceId($id) ? $id : null;
    }

    protected function multipartUploadLimit(): int
    {
        return self::MULTIPART_UPLOAD_LIMIT;
    }

    /**
     * Return a stream with a known size, and a callback that releases it without closing the caller's resource.
     *
     * @param string|resource|StreamInterface $contents
     * @return array{0: StreamInterface, 1: int, 2: callable(): void}
     */
    protected function prepareUploadStream($contents): array
    {
        if (is_string($contents)) {
            $stream = Utils::streamFor($contents);

            return [$stream, strlen($contents), fn () => $stream->close()];
        }

        $source = $contents instanceof StreamInterface ? $contents : Utils::streamFor($contents);
        // Detach a wrapped caller resource, so destroying the wrapper does not close it.
        $releaseSource = is_resource($contents) ? fn () => $source->detach() : fn () => null;

        $size = $source->getSize();
        if ($size !== null && $source->isSeekable()) {
            $source->rewind();

            return [$source, $size, $releaseSource];
        }

        // Unknown size: buffer to a temporary stream (memory up to 2 MB, then disk) to learn the size.
        $buffer = Utils::streamFor(Utils::tryFopen('php://temp/maxmemory:2097152', 'w+b'));
        try {
            Utils::copyToStream($source, $buffer);
            $buffer->rewind();
        } catch (Throwable $exception) {
            $buffer->close();
            throw $exception;
        } finally {
            $releaseSource();
        }

        return [$buffer, (int) $buffer->getSize(), fn () => $buffer->close()];
    }

    protected function multipartUpload(string $parentId, string $name, StreamInterface $stream): Response
    {
        // Build the content part header ourselves: Guzzle does not escape quotes in the filename.
        $disposition = 'form-data; name="content"; filename="' . addcslashes($name, '"\\') . '"';

        return $this->http()
            ->timeout($this->transferTimeout)
            ->attach('content', $stream, $name, ['Content-Disposition' => $disposition])
            ->attach('parent_id', $parentId)
            ->attach('filename', rawurlencode($name))
            ->attach('override-name-exist', 'true')
            ->post($this->baseUrl . '/api/v1/upload');
    }

    /**
     * Upload a large file to the WorkDrive upload server as a raw binary body.
     */
    protected function streamUpload(string $parentId, string $name, StreamInterface $stream): Response
    {
        return $this->http()
            ->timeout($this->transferTimeout)
            ->withHeaders([
                'x-filename' => rawurlencode($name),
                'x-parent_id' => $parentId,
                'upload-id' => bin2hex(random_bytes(16)),
                'x-streammode' => '1',
                'x-override-name-exist' => 'true',
            ])
            ->withBody($stream, 'application/octet-stream')
            ->post($this->uploadBaseUrl . '/workdrive-api/v1/stream/upload');
    }

    protected function getDownloadStream(string $id): StreamInterface
    {
        $response = $this->http()
            ->timeout($this->transferTimeout)
            ->withOptions(['stream' => true])
            ->get($this->downloadBaseUrl . '/v1/workdrive/download/' . rawurlencode($id));
        if (!$response->successful()) {
            $json = $response->json();
            $errorCode = is_array($json) ? ($json['errors'][0]['id'] ?? $json['error'] ?? null) : null;
            $invalidScope = in_array($errorCode, ['F7004', 'INVALID_OAUTHSCOPE'], true)
                || ($response->status() === 401 && $response->toPsrResponse()->getReasonPhrase() === 'INVALID_OAUTHSCOPE');
            $message = $invalidScope
                ? 'WorkDrive download has an invalid OAuth scope. Reauthorize with WorkDrive.files.READ and ZohoFiles.files.READ and replace the refresh token.'
                : $this->getErrorMessage($json, $response->status());
            $response->toPsrResponse()->getBody()->close();
            throw new WorkDriveException($message);
        }

        return $response->toPsrResponse()->getBody();
    }

    // ---------------------------------------------------------------------------------------------
    // Visibility
    // ---------------------------------------------------------------------------------------------

    protected function applyVisibility(string $id, string $visibility): void
    {
        if ($visibility === Visibility::PUBLIC) {
            $this->publish($id);
        } elseif ($visibility === Visibility::PRIVATE) {
            $this->removePublicShares($id);
        } else {
            throw new WorkDriveException('Unsupported visibility: ' . $visibility);
        }
    }

    /**
     * @param array{id: string, attributes: array} $entry
     */
    protected function isPublic(array $entry): bool
    {
        if ($entry['attributes']['is_published'] ?? false) {
            return true;
        }
        foreach ($this->getPermissions($entry['id']) as $permission) {
            if ($this->isPublicShare($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, mixed> the permission entries of a resource
     */
    protected function getPermissions(string $id): array
    {
        $response = $this->assertSuccessful(
            $this->makeRequest('get', '/api/v1/files/' . rawurlencode($id) . '/permissions')
        );

        $permissions = $response->json('data');
        if (!is_array($permissions)) {
            throw new WorkDriveException('Invalid permissions response');
        }

        return $permissions;
    }

    protected function isPublicShare(mixed $permission): bool
    {
        return $this->sharedType($permission)?->isPublic() ?? false;
    }

    protected function sharedType(mixed $permission): ?SharedType
    {
        if (!is_array($permission)) {
            return null;
        }
        $sharedType = $permission['attributes']['shared_type'] ?? null;

        return is_string($sharedType) ? SharedType::tryFrom($sharedType) : null;
    }

    /**
     * Remove the "publish" and "everyone" shares. Collaborator and team shares and external share links stay.
     */
    protected function removePublicShares(string $id): void
    {
        foreach ($this->getPermissions($id) as $permission) {
            if (!$this->isPublicShare($permission)) {
                continue;
            }
            if (!isset($permission['id']) || !is_scalar($permission['id'])) {
                throw new WorkDriveException('Public permission is missing its id');
            }

            $this->assertSuccessful(
                $this->makeRequest('delete', '/api/v1/permissions/' . rawurlencode((string) $permission['id']))
            );
        }
    }

    protected function publish(string $id): void
    {
        foreach ($this->getPermissions($id) as $permission) {
            if ($this->sharedType($permission) === SharedType::Publish) {
                return; // Already published.
            }
        }

        $this->assertSuccessful($this->makeRequest('post', '/api/v1/permissions', [
            'data' => [
                'attributes' => [
                    'resource_id' => $id,
                    'shared_type' => SharedType::Publish->value,
                    'role_id' => Role::View->value,
                ],
                'type' => ResourceType::Permissions->value,
            ],
        ]));
    }

    // ---------------------------------------------------------------------------------------------
    // HTTP and helpers
    // ---------------------------------------------------------------------------------------------

    protected function http(): PendingRequest
    {
        return Http::withToken($this->client->generateAccessToken(), 'Zoho-oauthtoken')->accept('application/vnd.api+json');
    }

    protected function makeRequest(string $method, string $path, array $options = []): Response
    {
        return $this->http()->$method($this->baseUrl . $path, $options);
    }

    protected function assertSuccessful(Response $response): Response
    {
        $json = $response->json();
        if (!$response->successful() || (is_array($json) && !empty($json['errors']))) {
            throw new WorkDriveException($this->getErrorMessage($json, $response->status()));
        }

        return $response;
    }

    protected function isNotFound(Response $response): bool
    {
        if ($response->status() === 404) {
            return true;
        }
        if ($response->successful()) {
            return false;
        }

        $json = $response->json();
        $errorCode = is_array($json) ? ($json['errors'][0]['id'] ?? null) : null;

        return is_string($errorCode) && (ErrorCode::tryFrom($errorCode)?->isNotFound() ?? false);
    }

    protected function getErrorMessage(mixed $response, int $statusCode): string
    {
        if (!is_array($response)) {
            $response = [];
        }
        if (isset($response['errors'][0]['id'], $response['errors'][0]['title'])) {
            return $response['errors'][0]['id'] . ': ' . $response['errors'][0]['title'];
        }
        if ($statusCode === 409) {
            return 'A file or folder with the same name already exists';
        }

        return 'Unexpected response from WorkDrive (HTTP ' . $statusCode . ')';
    }

    /**
     * Run an operation and make sure every failure surfaces as a Flysystem exception.
     *
     * @template T
     * @param callable(): T $operation
     * @param class-string<FilesystemException&Throwable> $exceptionClass
     * @return T
     */
    protected function guard(callable $operation, string $exceptionClass): mixed
    {
        try {
            return $operation();
        } catch (FilesystemException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new $exceptionClass($exception->getMessage(), 0, $exception);
        }
    }

    protected function detectMimeType(string $name): ?string
    {
        return $name === '' ? null : $this->mimeTypeDetector->detectMimeTypeFromPath($name);
    }

    protected function toSeconds(array $attributes): ?int
    {
        if (!isset($attributes['modified_time_in_millisecond'])) {
            return null;
        }

        return intdiv((int) $attributes['modified_time_in_millisecond'], 1000);
    }

    protected function toSize(array $attributes): ?int
    {
        $size = $attributes['storage_info']['size_in_bytes'] ?? null;

        return $size === null ? null : (int) $size;
    }
}
