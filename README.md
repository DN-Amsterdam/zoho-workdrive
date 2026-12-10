# Flysystem adapter for Zoho Workdrive

[![Flysystem API version](https://img.shields.io/badge/Flysystem%20API-V2-blue?style=flat-square)](https://github.com/thephpleague/flysystem/)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/joytekmotion/zoho-workdrive.svg?label=Packagist&style=flat-square)](https://packagist.org/packages/joytekmotion/zoho-workdrive)
[![License](https://img.shields.io/github/license/joytekmotion/zoho-workdrive?label=License)](https://github.com/joytekmotion/zoho-workdrive/blob/1.x/LICENSE)

This package contains Laravel Flysystem adapter for Zoho Workdrive. Paths work like S3 keys (`reports/2024/summary.pdf`), relative to a root folder that you choose.

## Requirements
* PHP 8.1 or higher
* Laravel 8.x or higher

## Installation

You can install this package via composer:

```bash
composer require joytekmotion/zoho-workdrive
```

## Setup

* Add the following zoho credentials to your `.env` file:

```dotenv
ZOHO_CLIENT_ID=
ZOHO_CLIENT_SECRET=
ZOHO_REFRESH_TOKEN=
ZOHO_SCOPE=WorkDrive.files.ALL,ZohoFiles.files.READ,WorkDrive.files.sharing.CREATE,WorkDrive.files.sharing.DELETE
```
To get the `ZOHO_CLIENT_ID` and `ZOHO_CLIENT_SECRET`, you need to create a Zoho Self Client in the [Zoho Developer Console](https://accounts.zoho.com/developerconsole).

The defaults use Zoho's US data center. For an EU account, add these domain settings to `.env`:

```dotenv
ZOHO_OAUTH_BASE_URL=https://accounts.zoho.eu
ZOHO_WORKDRIVE_BASE_URL=https://www.zohoapis.eu/workdrive
ZOHO_WORKDRIVE_DOWNLOAD_BASE_URL=https://download.zoho.eu
ZOHO_WORKDRIVE_UPLOAD_BASE_URL=https://upload.zoho.eu
```

Do not add a trailing slash to `ZOHO_OAUTH_BASE_URL`: the OAuth refresh-token command appends `/oauth/v2/token` to this value.

* To generate refresh token, you can use the following command:

```bash
php artisan zoho-oauth:refresh-token {code}
```
Replace `{code}` with the authorization code you generated from [Zoho Developer Console](https://accounts.zoho.com/developerconsole), and copy the refresh token to your `.env` file.

The [download API](https://www.zoho.com/workdrive/developer/docs/api/v1/download-file.html) requires both `WorkDrive.files.READ` (or `WorkDrive.files.ALL`) and `ZohoFiles.files.READ`. If the existing authorization omitted either scope, generate a new authorization code with both scopes and exchange it for a new refresh token. Changing `ZOHO_SCOPE` alone does not add permissions to an existing refresh token. Update the deployed configuration and reload any cached configuration or long-running workers.

A download HTTP 401 does not necessarily mean a scope is missing. Also verify the credentials and that the OAuth, API and download hosts match the account's data center. Do not share access or refresh tokens when diagnosing the error.


* Add the following disk configuration to your `config/filesystems.php` file:

```php
'workdrive' => [
    'driver' => 'workdrive',
    'client_id' => env('ZOHO_CLIENT_ID'),
    'client_secret' => env('ZOHO_CLIENT_SECRET'),
    'refresh_token' => env('ZOHO_REFRESH_TOKEN'),
    'oauth_base_url' => config('zoho.oauth_base_url'),
    // The WorkDrive folder that is the root of the disk, for example a team folder.
    // The ID is the last part of the folder's URL in WorkDrive.
    'root_folder_id' => env('ZOHO_WORKDRIVE_ROOT_FOLDER_ID'),
    'base_url' => env('ZOHO_WORKDRIVE_BASE_URL'),
    'download_base_url' => env('ZOHO_WORKDRIVE_DOWNLOAD_BASE_URL'),
    'upload_base_url' => env('ZOHO_WORKDRIVE_UPLOAD_BASE_URL'),
]
```

* Optional: The service provider will be automatically registered by Laravel. If you need to manually register the service provider, add the following to your `config/app.php` file:

```php
'providers' => [
    ...
    Joytekmotion\Zoho\Oauth\Providers\ZohoOauthServiceProvider::class,
    ...
]
```

* Add the driver by extending the `Storage` facade in your `AppServiceProvider` or any other service provider:
```php
namespace App\Providers;

use Illuminate\Support\Facades\Storage;
use Joytekmotion\Zoho\Workdrive\WorkDriveAdapter;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem;

public function boot()
{
    Storage::extend('workdrive', function ($app, $config) {
        $adapter = WorkDriveAdapter::fromConfig($config);
        // Optional: timeout in seconds for uploads and downloads (default 600, 0 disables it).
        $adapter->setTransferTimeout(600);
        return new FilesystemAdapter(
            new Filesystem($adapter, $config), $adapter, $config
        );
    });
}
```

`CachedSelfClient` reuses access tokens through Laravel's cache until shortly before their `expires_in` lifetime ends. It subtracts the refresh request time and a 60-second safety margin from the response lifetime before caching. Use a cache driver that supports atomic locks; in multi-server deployments, all application servers must share that cache. The cache contains bearer tokens, so restrict access to it and protect the cache backend appropriately.

* Optional: You can publish the configuration file using the following command:

```bash
php artisan vendor:publish --provider="Joytekmotion\Zoho\Oauth\Providers\ZohoOauthServiceProvider"
```

## Usage

Paths work like they do on S3:

* A path is relative to the root folder: `invoices/2024/march.pdf`.
* Missing folders are created when you write a file.
* Writing to an existing path replaces the file. WorkDrive keeps the old content as an earlier version.
* `../` cannot leave the root folder. Files outside the root folder are not reachable.

```php
use Illuminate\Support\Facades\Storage;

$disk = Storage::disk('workdrive');

$disk->put('invoices/2024/march.pdf', $contents);
$contents = $disk->get('invoices/2024/march.pdf');
$exists = $disk->exists('invoices/2024/march.pdf');
$disk->move('invoices/2024/march.pdf', 'archive/march.pdf');
$disk->copy('archive/march.pdf', 'archive/march-copy.pdf');
$disk->delete('archive/march-copy.pdf');

foreach ($disk->listContents('archive', true) as $item) {
    echo $item->path();                    // "archive/march.pdf"
    echo $item->extraMetadata()['id'];     // WorkDrive resource ID
}
```

### How it differs from S3
* **Deleting moves to the trash.** `delete()` and `deleteDirectory()` move the resource to the WorkDrive trash, where it can be restored. Trashed files do not exist for the adapter. Overwriting a file through `move()` also moves the old file to the trash.
* **Folders are real.** `createDirectory()` creates a WorkDrive folder. Empty folders stay until you delete them.
* **Each path segment is looked up by name.** Every operation lists the folders on the path, 50 entries per request. Deep paths and very large folders mean more API requests. Keep that in mind for Zoho's API rate limits.
* **Names are matched exactly.** If WorkDrive changes a name on upload, for example because of a character it does not allow, the file is not found under the original path.
* **Copy** uses WorkDrive's server-side copy when only the folder changes. Otherwise the adapter downloads and uploads the content.

### Visibility
* `public` publishes the file with view access (WorkDrive "publish" share).
* `private` removes the "publish" and "anyone on the internet" (`everyone`) shares. Shares with users, groups and teams stay in place. **External share links (`/api/v1/links`) are not removed.** Revoke those in WorkDrive yourself.
* `visibility()` reports `public` if the file is published or shared with everyone. Listings only check the published state.

### Large files
Files up to 250 MB are sent with the normal upload API. Larger files go to WorkDrive's stream upload endpoint. The maximum size there depends on your WorkDrive edition. Files with an unknown size (non-seekable streams) are first buffered to a temporary file to measure them.

### Data centers
The defaults are for the US data center. Set the environment variables above to use another region; they are passed to the adapter through the disk configuration. `ZOHO_OAUTH_BASE_URL` configures the OAuth host, and the three WorkDrive variables configure API, download and upload hosts. The `api_domain` in Zoho's OAuth token response is the authoritative API host for your account:

| Region | API base URL | Download base URL | Upload base URL |
|---|---|---|---|
| EU | `https://www.zohoapis.eu/workdrive` | `https://download.zoho.eu` | `https://upload.zoho.eu` |
| IN | `https://www.zohoapis.in/workdrive` | `https://download.zoho.in` | `https://upload.zoho.in` |
| AU | `https://www.zohoapis.com.au/workdrive` | `https://download.zoho.com.au` | `https://upload.zoho.com.au` |
| JP | `https://www.zohoapis.jp/workdrive` | `https://download.zoho.jp` | `https://upload.zoho.jp` |
| CA | `https://www.zohoapis.ca/workdrive` | `https://download.zohocloud.ca` | `https://upload.zohocloud.ca` |

### Security
The disk only reaches files inside the root folder. The OAuth token can still access everything the Zoho account can access, so keep the credentials secret and use an account with the least access you need.

## Upgrading from 1.x
Version 2 replaces resource-ID paths with S3-style paths. [ADR-001](docs/decisions/ADR-001-s3-style-paths-for-workdrive-adapter.md) explains the design and its trade-offs. This is a breaking change:

* The constructor takes the root folder ID as its second argument, and an optional upload base URL as its fifth.
* Paths are names relative to the root folder. Paths that contain resource IDs no longer work.
* `write()` always replaces an existing file. The `filename` and `override-name-exist` config options are removed.
* `private` visibility now also removes "everyone" shares.

## Testing

```bash
composer test
```

The suite runs Flysystem's shared adapter tests (the contract S3 and the other official adapters are tested against) against an in-memory imitation of the WorkDrive API. It does not call Zoho.

## Acknowledgements
This package is inspired by [flysystem-google-drive-ext](https://github.com/masbug/flysystem-google-drive-ext) created by [masbug](https://ko-fi.com/masbug).

## License
The MIT License (MIT). Please see [License File](LICENSE) for more information.
