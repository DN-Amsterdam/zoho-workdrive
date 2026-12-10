# ADR-001: S3-style paths for the WorkDrive Flysystem adapter

## Status
Accepted. Ships in 2.0 and replaces the resource-ID path model of 1.x.

## Date
2026-11-30

## Context

Zoho WorkDrive addresses every file and folder by an opaque **resource ID**. Its API has no endpoint that takes a path. Flysystem, and Laravel's `Storage` facade on top of it, assume path-addressed storage. Callers expect `put('a/b.txt')` followed by `get('a/b.txt')` to return the same file.

Version 1.x passed resource IDs through as Flysystem paths. That caused these problems:

- **Writes and reads used different paths.** A write took `parentId/filename`, but every other operation took a bare resource ID. A written file could not be read back by the same path, and `write()` did not return the new ID. The README examples did not work.
- **No boundary.** Any path reached any resource the OAuth account could access, which with `WorkDrive.files.ALL` is the whole drive. Paths were also concatenated into request URLs unvalidated, so `?`, `#` or `id/permissions` could target other endpoints.
- **Not Flysystem-compliant.** Behaviour around missing files, trashed files, overwrites, and the exception types diverged from the contract in `league/flysystem-adapter-test-utilities`.

The maintainers decided the adapter "should work the same as S3 would work regarding file paths". They also decided:

- external share links are left alone;
- there is no extra access restriction beyond the root folder;
- files over 250 MB are supported where the API allows.

Relevant API facts, taken from Zoho's OpenAPI spec (github.com/zoho/zohoworkdrive-oas) and the v1 docs:

- **Folder listing:** `GET /api/v1/files/{folder_id}/files` uses offset pagination with `page[limit]` (maximum 50) and `page[offset]`. It can answer `204 No Content`. It has no filter by exact name.
- **Delete:** a delete is a `PATCH` that sets `status` to `51` (trash). Status `61` means permanently deleted.
- **Upload:** `POST /api/v1/upload` (multipart) has a 250 MB limit. Larger files use `POST {upload host}/workdrive-api/v1/stream/upload` with a raw binary body. The upload host is regional, for example `upload.zoho.eu`.
- **Public shares:** a resource can be public through a `publish` share, an `everyone` share ("anyone on the internet") or an external share link (`/api/v1/links`).

## Decision

### 1. Paths are names relative to a configured root folder
The adapter takes a **root folder ID** as a required constructor argument. This can be a team folder, a My Folders folder or any other folder. A Flysystem path such as `invoices/2024/march.pdf` is relative to that folder, like an S3 key is relative to its bucket.

- **Normalization:** paths are normalized with Flysystem's `WhitespacePathNormalizer`. A path that climbs above the root (`../x`) throws `PathTraversalDetected`, and control characters throw `CorruptedPathDetected`.
- **Root folder ID:** must match `^[A-Za-z0-9_-]+$`. Otherwise the constructor throws `InvalidArgumentException`.
- **Path text never appears in a URL.** URLs only contain resource IDs that the API returned, and they are `rawurlencode`d. This removes the URL-injection class of bugs.
- **Boundary:** resources outside the root folder cannot be addressed. This is the only access boundary. The OAuth token itself can still reach everything the account can.

### 2. Paths are resolved by listing, segment by segment
`resolve()` walks the path from the root folder. For each segment it lists the current folder 50 entries at a time and matches the entry `name` **exactly**.

- **Trashed and deleted entries:** status `51` or `61` are skipped, so trashed files do not exist.
- **Missing folder:** a folder that disappears mid-walk (404, or error code `R004` or `R009`) counts as not found.
- **Cache:** there is no cache between operations. Every operation pays for the walk. This keeps the adapter correct when files change outside the process, for example in long-running queue workers. The cost is more API requests on deep paths and large folders.
- **Pagination:** cursor pagination (`page[next]`, 1000 entries per page) exists, but its response shape is not documented, so the adapter uses the documented offset pagination.

### 3. S3-like write, delete, move and copy semantics
| Operation | Behaviour |
|---|---|
| `write` / `writeStream` | Creates missing parent folders (`ensureDirectory`), then uploads with `override-name-exist=true`. An existing file gets a new top version, so it is overwritten. Fails if a folder exists at the path. Applies the `visibility` config option if it is given. |
| `createDirectory` | Idempotent `mkdir -p`. A `409` on creation (created concurrently) is resolved by looking the folder up. If the response has no ID, the folder is looked up by name. |
| `delete` | Moves the file to the WorkDrive trash. A missing path does nothing. A folder throws `UnableToDeleteFile`. |
| `deleteDirectory` | Moves the folder to the trash. A missing path does nothing. The root folder and files are refused. |
| `move` | Trashes an existing destination file (so it overwrites, and the old file stays restorable), then renames and/or re-parents the same resource, so its ID and shares are kept. When the destination folder already holds a file with the source's name, the move goes through a temporary name. |
| `copy` | Uses the server-side copy (`POST /files/{parent}/copy`) only when the folder changes and the name stays the same, and the destination is free. Otherwise it streams the content (download, then upload with override), so the destination name is exact and an existing file is overwritten. Visibility is retained by default (`retain_visibility`). |
| `listContents` | Yields paths relative to the root. The WorkDrive resource ID is in `extraMetadata()['id']`. A missing directory gives an empty listing. `deep` recurses into child folders. |

### 4. Uploads choose the endpoint by size
- **Size limit:** files up to `MULTIPART_UPLOAD_LIMIT` (250,000,000 bytes) use the multipart upload. Larger files use the stream upload, with these headers: `x-filename` (URL-encoded), `x-parent_id`, a random `upload-id`, `x-streammode: 1` and `x-override-name-exist: true`. The limit is the decimal reading of "250 MB", so a file near the limit takes the stream endpoint rather than risking a `413`.
- **Unknown size:** streams of unknown size, or non-seekable streams, are buffered into `php://temp` (memory up to 2 MB, then disk) to measure them.
- **Caller's resource:** a caller's resource is detached from its Guzzle wrapper after the upload and is never closed. The caller can still `fclose()` it.
- **Multipart filename:** the multipart `filename` field is URL-encoded, as the API docs require. The adapter builds the content part's `Content-Disposition` itself and escapes `"` and `\`, because Guzzle does not.
- **Timeout:** uploads and downloads use a transfer timeout of 600 s by default (`setTransferTimeout()`, 0 disables it), instead of Laravel's 30 s.
- **Regional hosts:** the API, download and upload hosts are separate constructor arguments.

### 5. Visibility maps onto public shares only
- `public` creates a `publish` share with role 34 (view), unless one already exists.
- `private` deletes `publish` and `everyone` shares. Shares with users, groups and teams are kept. **External share links are not touched**, which is deliberate.
- `visibility()` reports `public` when the file is published or has an `everyone` share. Listings only read `is_published`, to avoid one permissions request per entry.

### 6. Every failure is a Flysystem exception
- API failures inside the adapter throw an internal `WorkDriveException`, with messages like `R004: Resource not found`.
- Each public method wraps the failure in the matching Flysystem exception, for example `UnableToReadFile`, `UnableToCheckExistence` or `UnableToRetrieveMetadata`, and keeps the original as `previous`. This also covers network errors (`ConnectionException`) and OAuth token failures.
- Any 2xx response counts as success. The docs say 200, but 201 is possible for creates.

### 7. Verified against Flysystem's shared adapter test suite
- `tests/WorkDriveAdapterComplianceTest.php` runs `FilesystemAdapterTestCase` (the contract S3 and the other official adapters are tested against). It runs against `tests/Support/FakeWorkDrive.php`, an in-memory imitation of the endpoints above that follows the documented request and response shapes.
- `tests/WorkDriveAdapterTest.php` covers the WorkDrive-specific behaviour: pagination, trash handling, endpoint selection, header escaping and error wrapping.

## Consequences

- **Breaking change (2.0):**
  - the constructor gains `$rootFolderId` as its second argument and `$uploadBaseUrl` as its fifth;
  - the `filename` and `override-name-exist` config options are removed;
  - ID paths stop working.
- **Request cost grows with depth and folder size:** each operation needs at least one listing request per path segment, and one per 50 entries in each folder. This matters for Zoho's rate limits and for folders with thousands of files.
- **Names must round-trip:** if WorkDrive changes a name on upload, the file is not found under the original path. Exact, case-sensitive matching is assumed. WorkDrive's own case handling is unverified.
- **Moves are not atomic:** a failure partway through can leave the file under a temporary name or in the destination folder with its old name. Overwritten destinations stay in the trash.
- **Deletes are recoverable:** files go to the trash. Nothing in the adapter deletes permanently.
- **Not verified against a live account:**
  - whether create-folder, upload and copy responses include the new ID (the adapter falls back to a lookup by name);
  - the stream-upload success body;
  - how the API answers a duplicate publish (the adapter checks first);
  - case sensitivity of names.
- **Flysystem 2.x:** `composer.json` still allows `league/flysystem` `^2.1.1`, but the suite runs against 3.x only.

## Follow-up
- Run the compliance suite once against a real WorkDrive test folder to settle the unverified points.
- Consider an opt-in, short-lived cache of folder IDs if API rate limits become a problem.
- Consider the chunk upload API, which Zoho recommends for files over 1 GB.
