<?php

namespace Joytekmotion\Zoho\Workdrive\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;

/**
 * In-memory imitation of the WorkDrive API endpoints that the adapter uses.
 *
 * It follows the documented request and response shapes. Host names are ignored: requests are routed by path.
 */
final class FakeWorkDrive
{
    public const ROOT_ID = 'root0folder';

    /** @var array<string, array{id: string, parent: ?string, name: string, folder: bool, content: string, status: string, modified: int}> */
    public array $nodes = [];

    /** @var array<string, array{id: string, resource_id: string, shared_type: string}> */
    public array $permissions = [];

    /** @var list<array{method: string, url: string}> */
    public array $requests = [];

    /** @var list<array{method: string, path: string, headers: array, body: string, parts: array}> */
    public array $uploads = [];

    /** Return the new folder id when a folder is created (the response shape is not documented). */
    public bool $returnIdOnCreate = true;

    /** Answer the next folder creation with 409 after creating it, as if another process created it first. */
    public bool $conflictOnNextCreate = false;

    private int $sequence = 0;
    private int $clock;

    public function __construct()
    {
        $this->clock = time() * 1000;
        $this->nodes[self::ROOT_ID] = $this->node(self::ROOT_ID, null, 'root', true);
    }

    public function __invoke(Request $request): PromiseInterface
    {
        $this->requests[] = ['method' => $request->method(), 'url' => $request->url()];
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $method = $request->method();

        return match (true) {
            $method === 'GET' && preg_match('#/api/v1/files/([^/]+)/files$#', $path, $m) === 1
                => $this->listFolder($m[1], $query),
            $method === 'GET' && preg_match('#/api/v1/files/([^/]+)/permissions$#', $path, $m) === 1
                => $this->listPermissions($m[1]),
            $method === 'POST' && preg_match('#/api/v1/files/([^/]+)/copy$#', $path, $m) === 1
                => $this->copy($m[1], $request->data()),
            $method === 'POST' && str_ends_with($path, '/api/v1/files') => $this->createFolder($request->data()),
            $method === 'PATCH' && preg_match('#/api/v1/files/([^/]+)$#', $path, $m) === 1
                => $this->update($m[1], $request->data()),
            $method === 'POST' && str_ends_with($path, '/api/v1/upload') => $this->multipartUpload($request, $path),
            $method === 'POST' && str_ends_with($path, '/workdrive-api/v1/stream/upload')
                => $this->streamUpload($request, $path),
            $method === 'POST' && str_ends_with($path, '/api/v1/permissions') => $this->addPermission($request->data()),
            $method === 'DELETE' && preg_match('#/api/v1/permissions/([^/]+)$#', $path, $m) === 1
                => $this->deletePermission(rawurldecode($m[1])),
            $method === 'GET' && preg_match('#/v1/workdrive/download/([^/]+)$#', $path, $m) === 1
                => $this->download($m[1]),
            default => Http::response(['errors' => [['id' => 'F000', 'title' => 'Unknown route ' . $path]]], 500),
        };
    }

    // Test helpers ---------------------------------------------------------------------------------

    public function addFile(string $parentId, string $name, string $content = '', string $status = '1'): string
    {
        $id = $this->newId();
        $this->nodes[$id] = $this->node($id, $parentId, $name, false, $content, $status);

        return $id;
    }

    public function addFolder(string $parentId, string $name): string
    {
        $id = $this->newId();
        $this->nodes[$id] = $this->node($id, $parentId, $name, true);

        return $id;
    }

    public function share(string $resourceId, string $sharedType): string
    {
        $id = $resourceId . '-' . $sharedType;
        $this->permissions[$id] = ['id' => $id, 'resource_id' => $resourceId, 'shared_type' => $sharedType];

        return $id;
    }

    public function findActive(string $parentId, string $name): ?array
    {
        foreach ($this->nodes as $node) {
            if ($node['parent'] === $parentId && $node['name'] === $name && $node['status'] === '1') {
                return $node;
            }
        }

        return null;
    }

    public function requestCount(string $method, string $pattern): int
    {
        return count(array_filter(
            $this->requests,
            fn (array $request) => $request['method'] === $method && preg_match($pattern, $request['url']) === 1
        ));
    }

    // Routes -----------------------------------------------------------------------------------------

    private function listFolder(string $id, array $query): PromiseInterface
    {
        if (!$this->isActiveFolder($id)) {
            return $this->notFound();
        }

        $children = array_values(array_filter(
            $this->nodes,
            fn (array $node) => $node['parent'] === $id && $node['status'] === '1'
        ));
        usort($children, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        $limit = min(50, (int) ($query['page']['limit'] ?? 50));
        $offset = (int) ($query['page']['offset'] ?? 0);
        $page = array_slice($children, $offset, $limit);
        if ($page === []) {
            return Http::response(null, 204);
        }

        return Http::response(['data' => array_map(fn (array $node) => $this->resource($node), $page)], 200);
    }

    private function createFolder(array $data): PromiseInterface
    {
        $attributes = $data['data']['attributes'] ?? [];
        $parentId = (string) ($attributes['parent_id'] ?? '');
        $name = (string) ($attributes['name'] ?? '');
        if (!$this->isActiveFolder($parentId)) {
            return $this->notFound();
        }
        if ($this->findActive($parentId, $name) !== null) {
            return $this->conflict();
        }

        $id = $this->addFolder($parentId, $name);
        if ($this->conflictOnNextCreate) {
            $this->conflictOnNextCreate = false;

            return $this->conflict();
        }

        return Http::response($this->returnIdOnCreate ? ['data' => $this->resource($this->nodes[$id])] : [], 201);
    }

    private function update(string $id, array $data): PromiseInterface
    {
        if (!isset($this->nodes[$id])) {
            return $this->notFound();
        }
        $attributes = $data['data']['attributes'] ?? [];
        $node = $this->nodes[$id];

        if (isset($attributes['status'])) {
            $node['status'] = (string) $attributes['status'];
        }
        if (isset($attributes['name'])) {
            if ($this->findActive((string) $node['parent'], $attributes['name']) !== null) {
                return $this->conflict();
            }
            $node['name'] = $attributes['name'];
        }
        if (isset($attributes['parent_id'])) {
            if (!$this->isActiveFolder($attributes['parent_id'])) {
                return $this->notFound();
            }
            if ($this->findActive($attributes['parent_id'], $node['name']) !== null) {
                return $this->conflict();
            }
            $node['parent'] = $attributes['parent_id'];
        }

        $this->nodes[$id] = $node;

        return Http::response(['data' => $this->resource($node)], 200);
    }

    private function copy(string $parentId, array $data): PromiseInterface
    {
        $sourceId = (string) ($data['data']['attributes']['resource_id'] ?? '');
        if (!$this->isActiveFolder($parentId) || !isset($this->nodes[$sourceId])) {
            return $this->notFound();
        }
        $source = $this->nodes[$sourceId];
        if ($this->findActive($parentId, $source['name']) !== null) {
            return $this->conflict();
        }

        $id = $this->addFile($parentId, $source['name'], $source['content']);

        return Http::response(['data' => [$this->resource($this->nodes[$id])]], 200);
    }

    private function multipartUpload(Request $request, string $path): PromiseInterface
    {
        $parts = [];
        foreach ($request->data() as $part) {
            $parts[$part['name']] = $part;
        }
        $content = $this->stringify($parts['content']['contents'] ?? '');
        $this->uploads[] = [
            'method' => 'multipart',
            'path' => $path,
            'headers' => $request->headers(),
            'body' => $content,
            'parts' => $parts,
        ];

        return $this->store(
            (string) ($parts['parent_id']['contents'] ?? ''),
            rawurldecode((string) ($parts['filename']['contents'] ?? '')),
            $content,
            ($parts['override-name-exist']['contents'] ?? 'false') === 'true'
        );
    }

    private function streamUpload(Request $request, string $path): PromiseInterface
    {
        $content = $request->body();
        $this->uploads[] = [
            'method' => 'stream',
            'path' => $path,
            'headers' => $request->headers(),
            'body' => $content,
            'parts' => [],
        ];

        return $this->store(
            (string) ($request->header('x-parent_id')[0] ?? ''),
            rawurldecode((string) ($request->header('x-filename')[0] ?? '')),
            $content,
            ($request->header('x-override-name-exist')[0] ?? 'false') === 'true'
        );
    }

    private function store(string $parentId, string $name, string $content, bool $override): PromiseInterface
    {
        if (!$this->isActiveFolder($parentId)) {
            return $this->notFound();
        }

        $existing = $this->findActive($parentId, $name);
        if ($existing !== null) {
            if ($existing['folder'] || !$override) {
                return $this->conflict();
            }
            $this->nodes[$existing['id']]['content'] = $content;
            $this->nodes[$existing['id']]['modified'] = $this->clock += 1000;
            $id = $existing['id'];
        } else {
            $id = $this->addFile($parentId, $name, $content);
        }

        return Http::response(['data' => [[
            'attributes' => ['resource_id' => $id, 'parent_id' => $parentId, 'FileName' => $name],
            'type' => 'files',
        ]]], 200);
    }

    private function download(string $id): PromiseInterface
    {
        $node = $this->nodes[$id] ?? null;
        if ($node === null || $node['folder'] || $node['status'] !== '1') {
            return $this->notFound();
        }

        return Http::response($node['content'], 200, ['Content-Type' => 'application/octet-stream']);
    }

    private function listPermissions(string $id): PromiseInterface
    {
        if (!isset($this->nodes[$id])) {
            return $this->notFound();
        }

        $data = [];
        foreach ($this->permissions as $permission) {
            if ($permission['resource_id'] === $id) {
                $data[] = [
                    'id' => $permission['id'],
                    'type' => 'permissions',
                    'attributes' => [
                        'resource_id' => $id,
                        'shared_type' => $permission['shared_type'],
                        'role_id' => 34,
                    ],
                ];
            }
        }

        return Http::response(['data' => $data], 200);
    }

    private function addPermission(array $data): PromiseInterface
    {
        $attributes = $data['data']['attributes'] ?? [];
        $resourceId = (string) ($attributes['resource_id'] ?? '');
        $sharedType = (string) ($attributes['shared_type'] ?? '');
        if (!isset($this->nodes[$resourceId])) {
            return $this->notFound();
        }
        if (isset($this->permissions[$resourceId . '-' . $sharedType])) {
            // Strict on purpose: the real API's answer to a duplicate share is not documented.
            return $this->conflict();
        }

        $id = $this->share($resourceId, $sharedType);

        return Http::response(['data' => ['id' => $id, 'type' => 'permissions']], 200);
    }

    private function deletePermission(string $id): PromiseInterface
    {
        if (!isset($this->permissions[$id])) {
            return $this->notFound();
        }
        unset($this->permissions[$id]);

        return Http::response(null, 200);
    }

    // Internals ------------------------------------------------------------------------------------

    private function node(string $id, ?string $parent, string $name, bool $folder, string $content = '', string $status = '1'): array
    {
        return [
            'id' => $id,
            'parent' => $parent,
            'name' => $name,
            'folder' => $folder,
            'content' => $content,
            'status' => $status,
            'modified' => $this->clock += 1000,
        ];
    }

    private function resource(array $node): array
    {
        return [
            'id' => $node['id'],
            'type' => 'files',
            'attributes' => [
                'name' => $node['name'],
                'is_folder' => $node['folder'],
                'is_published' => isset($this->permissions[$node['id'] . '-publish']),
                'status' => $node['status'],
                'parent_id' => $node['parent'],
                'type' => $node['folder'] ? 'folder' : 'file',
                'modified_time_in_millisecond' => $node['modified'],
                'storage_info' => ['size_in_bytes' => strlen($node['content'])],
            ],
        ];
    }

    private function isActiveFolder(string $id): bool
    {
        return isset($this->nodes[$id]) && $this->nodes[$id]['folder'] && $this->nodes[$id]['status'] === '1';
    }

    private function stringify(mixed $contents): string
    {
        if ($contents instanceof StreamInterface) {
            return (string) $contents;
        }
        if (is_resource($contents)) {
            rewind($contents);

            return (string) stream_get_contents($contents);
        }

        return (string) $contents;
    }

    private function newId(): string
    {
        return 'res' . str_pad((string) ++$this->sequence, 6, '0', STR_PAD_LEFT);
    }

    private function notFound(): PromiseInterface
    {
        return Http::response(['errors' => [['id' => 'R004', 'title' => 'Resource not found']]], 404);
    }

    private function conflict(): PromiseInterface
    {
        return Http::response(['errors' => [['id' => 'R005', 'title' => 'Name already exists']]], 409);
    }
}
