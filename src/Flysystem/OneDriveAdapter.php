<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Flysystem;

use Exception;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToGeneratePublicUrl;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UrlGeneration\PublicUrlGenerator;
use Microsoft\Graph\Exception\GraphException;
use Microsoft\Graph\Graph;
use Microsoft\Graph\Model\DriveItem;
use Microsoft\Graph\Model\UploadSession;
use stdClass;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class OneDriveAdapter implements FilesystemAdapter, PublicUrlGenerator
{
    /**
     * Key the webUrl of a listed item is exposed under in the extra metadata of the returned
     * StorageAttributes. Reading it from a listing avoids one Graph request per item.
     */
    public const WEB_URL_METADATA_KEY = 'webUrl';

    private const DOWNLOAD_URL_PROPERTY = '@microsoft.graph.downloadUrl';

    private const HTTP_NOT_FOUND = 404;

    private Graph $graph;
    private string $drive;
    private array $options = [];
    private HttpClientInterface $httpClient;

    /**
     * @throws Exception
     */
    public function __construct(Graph $graph, string $drive, HttpClientInterface $httpClient, array $options = [])
    {
        $this->graph = $graph;
        $this->drive = $drive;
        $this->httpClient = $httpClient;

        $default_options = [
            'request_timeout' => 90,
            'chunk_size' => 320 * 1024 * 10,
            'directory_type' => 'drive',
        ];

        $this->options = array_merge($default_options, $options);

        if ($this->options['chunk_size'] % (320 * 1024) !== 0) {
            throw new Exception('Chunk size must be a multiple of 320KB');
        }
    }

    private function getDriveRootUrl(): string
    {
        return '/' . $this->options['directory_type'] . '/' . $this->drive . '/root';
    }

    private function buildItemUrl(string $path): string
    {
        $path = trim($path, '/');
        if ($path === '' || $path === '.') {
            return $this->getDriveRootUrl();
        }
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
        return $this->getDriveRootUrl() . ':/' . $encodedPath;
    }

    /**
     * Only a missing item means "does not exist". Any other failure, e.g. an expired token or an
     * unreachable Graph API, is passed on: answering false would make a caller believe the file is
     * gone and silently skip it.
     *
     * @throws UnableToCheckFileExistence
     */
    public function fileExists(string $path): bool
    {
        try {
            return $this->getDriveItem($path)->getFile() !== null;
        } catch (\Throwable $throwable) {
            if ($this->isNotFound($throwable)) {
                return false;
            }

            throw UnableToCheckFileExistence::forLocation($path, $throwable);
        }
    }

    /**
     * @see fileExists()
     *
     * @throws UnableToCheckDirectoryExistence
     */
    public function directoryExists(string $path): bool
    {
        try {
            return $this->getDriveItem($path)->getFolder() !== null;
        } catch (\Throwable $throwable) {
            if ($this->isNotFound($throwable)) {
                return false;
            }

            throw UnableToCheckDirectoryExistence::forLocation($path, $throwable);
        }
    }

    private function isNotFound(\Throwable $throwable): bool
    {
        return $throwable instanceof BadResponseException
            && $throwable->getResponse()->getStatusCode() === self::HTTP_NOT_FOUND;
    }

    public function write(string $path, string $contents, ?Config $config = null): void
    {
        if (strlen($contents) > 4194304) {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $contents);
            rewind($stream);
            $this->writeStream($path, $stream, $config);
            return;
        }

        $path = trim($path, '/');

        $this->graph
            ->createRequest('PUT', $this->buildItemUrl($path) . ':/content')
            ->addHeaders(['Content-Type' => 'text/plain'])
            ->attachBody($contents)
            ->execute();
    }

    /**
     * @throws GuzzleException
     * @throws GraphException
     * @throws TransportExceptionInterface
     */
    public function writeStream(string $path, $contents, ?Config $config = null): void
    {
        $path = trim($path, '/');
        $uploadSession = $this->createUploadSession($path);
        $uploadUrl = $uploadSession->getUploadUrl();

        $chunkSize = $config?->withDefaults($this->options)->get('chunk_size') ?? $this->options['chunk_size'];
        $offset = 0;
        $meta = fstat($contents);

        while ($chunk = fread($contents, $chunkSize)) {
            $this->uploadChunk($uploadUrl, $chunk, $meta['size'], $offset);
            $offset += strlen($chunk);
        }
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     */
    private function uploadChunk(string $uploadUrl, string $chunk, int $fileSize, int $firstByte): void
    {
        $chunkSize =  strlen($chunk);
        $lastByte = $firstByte + $chunkSize - 1;
        $headers = [
            'Content-Range' => "bytes $firstByte-$lastByte/$fileSize",
            'Content-Length' => (string) $chunkSize,
        ];

        $response = $this->httpClient->request('PUT', $uploadUrl, [
            'body' => $chunk,
            'headers' => $headers,
        ]);

        if ($response->getStatusCode() >= 400) {
            throw new Exception("Upload failed with status {$response->getStatusCode()}");
        }
    }

    /**
     * @throws GuzzleException
     * @throws GraphException
     */
    private function createUploadSession(string $path): UploadSession
    {
        return $this->graph
            ->createRequest('POST', $this->buildItemUrl($path) . ':/createUploadSession')
            ->setReturnType(UploadSession::class)
            ->execute();
    }

    public function read(string $path): string
    {
        try {
            $response = $this->httpClient->request('GET', $this->getDownloadUrl($path));
            return $response->getContent();
        } catch (\Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * @return resource
     */
    public function readStream(string $path)
    {
        try {
            // toStream() already returns a PHP stream resource, there is nothing to detach from.
            return $this->httpClient->request('GET', $this->getDownloadUrl($path))->toStream(true);
        } catch (\Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * @throws GraphException
     * @throws GuzzleException
     */
    public function delete(string $path): void
    {
        $this->graph->createRequest('DELETE', $this->buildItemUrl($path))->execute();
    }

    public function deleteDirectory(string $path): void
    {
        $this->delete($path);
    }

    /**
     * @throws GuzzleException
     * @throws GraphException
     */
    public function createDirectory(string $path, ?Config $config = null): void
    {
        $parentPath = dirname($path);
        $dirName = basename($path);

        $this->graph
            ->createRequest('POST', $this->buildItemUrl($parentPath) . ($parentPath === '.' ? '' : ':') . '/children')
            ->attachBody([
                'name' => $dirName,
                'folder' => new stdClass(),
            ])
            ->setReturnType(DriveItem::class)
            ->execute();
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'Unsupported Operation');
    }

    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, 'Unsupported Operation');
    }

    public function move(string $source, string $destination, ?Config $config = null): void
    {
        try {
            $this->graph
                ->createRequest('PATCH', $this->buildItemUrl($source))
                ->attachBody($this->buildRelocationBody($destination))
                ->execute();
        } catch (\Throwable $throwable) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $throwable);
        }
    }

    public function copy(string $source, string $destination, ?Config $config = null): void
    {
        try {
            $this->graph
                ->createRequest('POST', $this->buildItemUrl($source) . ':/copy')
                ->attachBody($this->buildRelocationBody($destination))
                ->execute();
        } catch (\Throwable $throwable) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $throwable);
        }
    }

    /**
     * Graph only accepts an item id (or a "/drives/{driveId}/root:/..." path) inside
     * parentReference, never the addressing url used for the request itself.
     *
     * @return array<string, mixed>
     * @throws GraphException
     * @throws GuzzleException
     */
    private function buildRelocationBody(string $destination): array
    {
        $destinationDirectory = dirname($destination);

        return [
            'parentReference' => [
                'id' => $this->getDriveItem($destinationDirectory)->getId(),
            ],
            'name' => basename($destination),
            '@microsoft.graph.conflictBehavior' => 'replace',
        ];
    }

    /**
     * @throws GraphException
     * @throws GuzzleException
     */
    public function mimeType(string $path): FileAttributes
    {
        $driveItem = $this->getDriveItem($path);
        return new FileAttributes($path, $driveItem->getSize(), null, $driveItem->getLastModifiedDateTime()->getTimestamp(), $driveItem->getFile()->getMimeType());
    }

    /**
     * @throws GuzzleException
     * @throws GraphException
     */
    public function lastModified(string $path): FileAttributes
    {
        $file = $this->getDriveItem($path);
        return new FileAttributes($path, $file->getSize(), null, $file->getLastModifiedDateTime()->getTimestamp());
    }

    /**
     * @throws GuzzleException
     * @throws GraphException
     */
    public function fileSize(string $path): FileAttributes
    {
        $driveItem = $this->getDriveItem($path);
        return new FileAttributes($path, $driveItem->getSize());
    }

    /**
     * The webUrl of a driveItem is the permanent SharePoint/OneDrive address of the item. It always
     * points at the current location, so it must never be cached across a move.
     *
     * @throws UnableToGeneratePublicUrl
     */
    public function publicUrl(string $path, Config $config): string
    {
        try {
            $webUrl = $this->getDriveItem($path)->getWebUrl();
        } catch (\Throwable $throwable) {
            throw UnableToGeneratePublicUrl::dueToError($path, $throwable);
        }

        if (!is_string($webUrl) || '' === $webUrl) {
            throw new UnableToGeneratePublicUrl('the driveItem exposes no webUrl', $path);
        }

        return $webUrl;
    }

    /**
     * The pre-authenticated download url is only exposed as an additional property of the
     * driveItem, it is not part of the typed model.
     *
     * @throws GraphException
     * @throws GuzzleException
     */
    private function getDownloadUrl(string $path): string
    {
        $downloadUrl = $this->getDriveItem($path)->getProperties()[self::DOWNLOAD_URL_PROPERTY] ?? null;

        if (!is_string($downloadUrl) || '' === $downloadUrl) {
            throw new Exception(sprintf('No download url available for "%s".', $path));
        }

        return $downloadUrl;
    }

    /**
     * @throws GraphException
     * @throws GuzzleException
     */
    private function getDriveItem(string $path): DriveItem
    {
        return $this->graph
            ->createRequest('GET', $this->buildItemUrl($path))
            ->setReturnType(DriveItem::class)
            ->execute();
    }

    /**
     * @return iterable<StorageAttributes>
     * @throws \Exception
     */
    public function listContents(string $path, bool $deep = true): iterable
    {
        try {
            $rootPath = trim($path, '/');
            $url = $rootPath ? $this->buildItemUrl($rootPath) . ':/children' : $this->getDriveRootUrl() . '/children';

            $items = $this->fetchDriveItems($url);

            if ($deep) {
                $folders = array_filter($items, fn(DriveItem $item) => $item->getFolder() !== null);

                while (!empty($folders)) {
                    $folder = array_pop($folders);
                    $children = $this->fetchDriveItems($this->buildItemUrl($this->buildRelativePath($folder)) . ':/children');
                    $items = array_merge($items, $children);
                    $folders = array_merge($folders, array_filter($children, fn(DriveItem $child) => $child->getFolder() !== null));
                }
            }

            return $this->convertDriveItemsToStorageAttributes($items);
        } catch (\Throwable $e) {
            throw new \Exception('Error listing contents: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return DriveItem[]
     * @throws \Microsoft\Graph\Exception\GraphException
     */
    private function fetchDriveItems(string $url): array
    {
        $request = $this->graph->createCollectionRequest('GET', $url)->setReturnType(DriveItem::class);
        $items = [];

        while (!$request->isEnd()) {
            $items = array_merge($items, $request->getPage());
        }

        return $items;
    }

    /**
     * @param DriveItem[] $driveItems
     * @return StorageAttributes[]
     */
    private function convertDriveItemsToStorageAttributes(array $driveItems): array
    {
        return array_map(function (DriveItem $item) {
            $isFile = $item->getFile() !== null;
            $class = $isFile ? FileAttributes::class : DirectoryAttributes::class;

            return $class::fromArray([
                StorageAttributes::ATTRIBUTE_TYPE => $isFile ? StorageAttributes::TYPE_FILE : StorageAttributes::TYPE_DIRECTORY,
                StorageAttributes::ATTRIBUTE_PATH => $this->buildRelativePath($item),
                StorageAttributes::ATTRIBUTE_LAST_MODIFIED => $item->getLastModifiedDateTime()?->getTimestamp(),
                StorageAttributes::ATTRIBUTE_FILE_SIZE => $isFile ? $item->getSize() : null,
                StorageAttributes::ATTRIBUTE_MIME_TYPE => $isFile ? $item->getFile()->getMimeType() : null,
                StorageAttributes::ATTRIBUTE_EXTRA_METADATA => $this->buildExtraMetadata($item),
                'visibility' => 'public',
            ]);
        }, $driveItems);
    }

    /**
     * @return array<string, string>
     */
    private function buildExtraMetadata(DriveItem $item): array
    {
        $webUrl = $item->getWebUrl();

        if (!is_string($webUrl) || '' === $webUrl) {
            return [];
        }

        return [self::WEB_URL_METADATA_KEY => $webUrl];
    }

    /**
     * Graph reports parentReference.path as "/drives/{driveId}/root:/some/folder", which never
     * matches the addressing url this adapter builds. Everything up to and including "root:" is
     * therefore stripped generically to get back to a drive relative path.
     */
    private function buildRelativePath(DriveItem $item): string
    {
        $parentPath = (string) $item->getParentReference()?->getPath();
        $relativeParentPath = preg_replace('#^.*/root:#', '', $parentPath) ?? '';

        return ltrim(rtrim($relativeParentPath, '/') . '/' . $item->getName(), '/');
    }
}
