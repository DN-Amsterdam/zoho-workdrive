<?php

namespace Joytekmotion\Zoho\Workdrive\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use Joytekmotion\Zoho\Oauth\Contracts\Client;
use Joytekmotion\Zoho\Workdrive\Tests\Support\FakeWorkDrive;
use Joytekmotion\Zoho\Workdrive\Tests\Support\UsesFakeWorkDrive;
use Joytekmotion\Zoho\Workdrive\WorkDriveAdapter;
use League\Flysystem\Config;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

class WorkDriveAdapterTest extends TestCase
{
    use UsesFakeWorkDrive;

    private FakeWorkDrive $fake;
    private WorkDriveAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = self::bootFakeWorkDrive();
        $this->adapter = new WorkDriveAdapter(self::fakeClient(), FakeWorkDrive::ROOT_ID);
    }

    // Paths ----------------------------------------------------------------------------------------

    public function testConstructorRejectsAnInvalidRootFolderId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WorkDriveAdapter(self::fakeClient(), 'root/../other');
    }

    public function testWritingCreatesMissingFoldersAndResolvesPathsByName(): void
    {
        $this->adapter->write('reports/2024/summary.txt', 'contents', new Config());

        $reports = $this->fake->findActive(FakeWorkDrive::ROOT_ID, 'reports');
        $year = $this->fake->findActive($reports['id'], '2024');
        $file = $this->fake->findActive($year['id'], 'summary.txt');
        self::assertTrue($reports['folder']);
        self::assertSame('contents', $file['content']);
        self::assertSame('contents', $this->adapter->read('reports/2024/summary.txt'));
    }

    public function testDownloadsUseZohoOAuthAuthorizationScheme(): void
    {
        $this->fake->addFile(FakeWorkDrive::ROOT_ID, 'download.txt', 'contents');
        $fake = $this->fake;
        $authorizationHeaders = [];
        self::replaceHttpFake(function (Request $request) use ($fake, &$authorizationHeaders) {
            $authorization = $request->toPsrRequest()->getHeaderLine('Authorization');
            $authorizationHeaders[] = $authorization;
            if (str_contains($request->url(), '/v1/workdrive/download/')
                && $authorization !== 'Zoho-oauthtoken test-access-token'
            ) {
                return \Illuminate\Support\Facades\Http::response([], 401);
            }

            return $fake($request);
        });

        $stream = $this->adapter->readStream('download.txt');

        self::assertIsResource($stream);
        self::assertSame('contents', stream_get_contents($stream));
        fclose($stream);
        self::assertNotEmpty($authorizationHeaders);
        foreach ($authorizationHeaders as $authorization) {
            self::assertSame('Zoho-oauthtoken test-access-token', $authorization);
        }
    }

    public function testPathTextIsNeverSentInRequestUrls(): void
    {
        $this->adapter->write('secret?x=1/a#b.txt', 'contents', new Config());
        $this->adapter->read('secret?x=1/a#b.txt');

        foreach ($this->fake->requests as $request) {
            self::assertStringNotContainsString('secret', $request['url']);
        }
    }

    public function testPathsCannotEscapeTheRootFolder(): void
    {
        try {
            $this->adapter->read('../outside.txt');
            self::fail('Expected path traversal to be rejected');
        } catch (PathTraversalDetected) {
        }

        self::assertSame([], $this->fake->requests);
    }

    public function testFilesOutsideTheRootFolderAreNotReachable(): void
    {
        $outside = $this->fake->addFolder('another-root', 'other');
        $this->fake->addFile($outside, 'file.txt', 'other contents');

        self::assertFalse($this->adapter->fileExists('other/file.txt'));
        self::assertFalse($this->adapter->fileExists('file.txt'));
    }

    public function testControlCharactersInPathsAreRejected(): void
    {
        $this->expectException(CorruptedPathDetected::class);

        $this->adapter->write("folder/a.txt\r\nContent-Disposition: form-data; name=\"parent_id\"", 'x', new Config());
    }

    public function testQuotesInFileNamesAreEscapedInTheMultipartHeader(): void
    {
        $this->adapter->write('folder/say "hi".txt', 'contents', new Config());

        $parts = $this->fake->uploads[0]['parts'];
        self::assertSame('form-data; name="content"; filename="say \"hi\".txt"', $parts['content']['headers']['Content-Disposition']);
        self::assertSame(rawurlencode('say "hi".txt'), $parts['filename']['contents']);
        self::assertSame('contents', $this->adapter->read('folder/say "hi".txt'));
    }

    public function testUtf8FileNamesAreUrlEncodedInTheFilenameField(): void
    {
        $this->adapter->write('résumé final.txt', 'contents', new Config());

        $parts = $this->fake->uploads[0]['parts'];
        self::assertSame('r%C3%A9sum%C3%A9%20final.txt', $parts['filename']['contents']);
        self::assertTrue($this->adapter->fileExists('résumé final.txt'));
    }

    // Uploads ----------------------------------------------------------------------------------------

    public function testWritingOverwritesAnExistingFile(): void
    {
        $this->adapter->write('a.txt', 'first', new Config());
        $this->adapter->write('a.txt', 'second', new Config());

        self::assertSame('second', $this->adapter->read('a.txt'));
        self::assertSame('true', $this->fake->uploads[1]['parts']['override-name-exist']['contents']);
        self::assertCount(1, iterator_to_array($this->adapter->listContents('', false), false));
    }

    public function testWritingOverADirectoryFails(): void
    {
        $this->adapter->createDirectory('taken', new Config());

        $this->expectException(UnableToWriteFile::class);

        $this->adapter->write('taken', 'contents', new Config());
    }

    public function testLargeFilesUseTheStreamUploadEndpoint(): void
    {
        $adapter = new SmallLimitWorkDriveAdapter(self::fakeClient(), FakeWorkDrive::ROOT_ID);

        $adapter->write('big/file name.bin', '12345', new Config());

        $upload = $this->fake->uploads[0];
        self::assertSame('stream', $upload['method']);
        self::assertSame('/workdrive-api/v1/stream/upload', $upload['path']);
        self::assertSame(['file%20name.bin'], $upload['headers']['x-filename']);
        self::assertSame(['1'], $upload['headers']['x-streammode']);
        self::assertSame(['true'], $upload['headers']['x-override-name-exist']);
        self::assertSame(['application/octet-stream'], $upload['headers']['Content-Type']);
        self::assertNotEmpty($upload['headers']['upload-id'][0]);
        self::assertSame('12345', $adapter->read('big/file name.bin'));
    }

    public function testFilesAtTheLimitUseMultipartUpload(): void
    {
        $adapter = new SmallLimitWorkDriveAdapter(self::fakeClient(), FakeWorkDrive::ROOT_ID);

        $adapter->write('file.bin', '1234', new Config());

        self::assertSame('multipart', $this->fake->uploads[0]['method']);
    }

    public function testUnknownSizeStreamsAreMeasuredBeforeChoosingTheEndpoint(): void
    {
        $adapter = new SmallLimitWorkDriveAdapter(self::fakeClient(), FakeWorkDrive::ROOT_ID);

        $adapter->writeStream('file.bin', $this->unknownSizeStream('12345'), new Config());

        self::assertSame('stream', $this->fake->uploads[0]['method']);
        self::assertSame('12345', $adapter->read('file.bin'));
    }

    public function testUploadsUseTheConfiguredRegionalHosts(): void
    {
        $adapter = new SmallLimitWorkDriveAdapter(
            self::fakeClient(),
            FakeWorkDrive::ROOT_ID,
            'https://www.zohoapis.eu/workdrive',
            'https://download.zoho.eu',
            'https://upload.zoho.eu'
        );

        $adapter->write('a.bin', '123456', new Config());
        $adapter->read('a.bin');

        $hosts = array_unique(array_map(fn ($request) => parse_url($request['url'], PHP_URL_HOST), $this->fake->requests));
        sort($hosts);
        self::assertSame(['download.zoho.eu', 'upload.zoho.eu', 'www.zohoapis.eu'], $hosts);
    }

    public function testConfigFactoryUsesRegionalHostsForUploadsAndDownloads(): void
    {
        $this->useCachedTestToken();
        $adapter = SmallLimitWorkDriveAdapter::fromConfig([
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'refresh_token' => 'refresh-token',
            'root_folder_id' => FakeWorkDrive::ROOT_ID,
            'oauth_base_url' => 'https://accounts.zoho.eu/',
            'base_url' => 'https://www.zohoapis.eu/workdrive/',
            'download_base_url' => 'https://download.zoho.eu/',
            'upload_base_url' => 'https://upload.zoho.eu/',
        ]);

        $adapter->write('small.txt', '1234', new Config());
        $adapter->write('large.bin', '123456', new Config());
        $adapter->read('small.txt');
        $adapter->read('large.bin');

        $hosts = array_unique(array_map(fn ($request) => parse_url($request['url'], PHP_URL_HOST), $this->fake->requests));
        sort($hosts);
        self::assertSame(['download.zoho.eu', 'upload.zoho.eu', 'www.zohoapis.eu'], $hosts);
        self::assertSame(['multipart', 'stream'], array_column($this->fake->uploads, 'method'));
    }

    public function testConfigFactoryKeepsUSHostsAsTheDefaults(): void
    {
        $this->useCachedTestToken();
        $adapter = SmallLimitWorkDriveAdapter::fromConfig([
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'refresh_token' => 'refresh-token',
            'root_folder_id' => FakeWorkDrive::ROOT_ID,
        ]);

        $adapter->write('file.txt', '123456', new Config());
        $adapter->read('file.txt');

        $hosts = array_unique(array_map(fn ($request) => parse_url($request['url'], PHP_URL_HOST), $this->fake->requests));
        sort($hosts);
        self::assertSame(['download.zoho.com', 'upload.zoho.com', 'www.zohoapis.com'], $hosts);
        self::assertSame('stream', $this->fake->uploads[0]['method']);
        $client = (new \ReflectionProperty(WorkDriveAdapter::class, 'client'))->getValue($adapter);
        self::assertSame(
            'https://accounts.zoho.com',
            (new \ReflectionProperty(\Joytekmotion\Zoho\Oauth\SelfClient::class, 'baseUrl'))->getValue($client)
        );
    }

    public function testConfigFactoryBuildsCachedOAuthClientAndNormalizesItsBaseUrl(): void
    {
        $adapter = WorkDriveAdapter::fromConfig([
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'refresh_token' => 'refresh-token',
            'root_folder_id' => FakeWorkDrive::ROOT_ID,
            'oauth_base_url' => 'https://accounts.zoho.eu/',
        ]);

        $client = (new \ReflectionProperty(WorkDriveAdapter::class, 'client'))->getValue($adapter);
        self::assertInstanceOf(\Joytekmotion\Zoho\Workdrive\CachedSelfClient::class, $client);
        self::assertSame(
            'https://accounts.zoho.eu',
            (new \ReflectionProperty(\Joytekmotion\Zoho\Oauth\SelfClient::class, 'baseUrl'))->getValue($client)
        );
    }

    public function testWriteStreamDoesNotCloseTheCallersResource(): void
    {
        $resource = fopen('php://temp', 'w+b');
        fwrite($resource, 'contents');
        rewind($resource);

        $this->adapter->writeStream('a.txt', $resource, new Config());
        self::assertSame('contents', $this->adapter->read('a.txt'));

        // Drop every reference to the request (the fake records it), so stream wrappers are destroyed.
        $this->fake = self::bootFakeWorkDrive();
        gc_collect_cycles();

        self::assertIsResource($resource);
        self::assertTrue(fclose($resource));
    }

    // Folders and listings ----------------------------------------------------------------------------

    public function testFolderCreatedConcurrentlyIsReused(): void
    {
        $this->fake->conflictOnNextCreate = true;

        $this->adapter->write('shared/a.txt', 'contents', new Config());

        self::assertSame('contents', $this->adapter->read('shared/a.txt'));
    }

    public function testNewFolderIdIsLookedUpWhenTheResponseHasNone(): void
    {
        $this->fake->returnIdOnCreate = false;

        $this->adapter->write('nested/deeper/a.txt', 'contents', new Config());

        self::assertSame('contents', $this->adapter->read('nested/deeper/a.txt'));
    }

    public function testListingFetchesEveryPage(): void
    {
        $folder = $this->fake->addFolder(FakeWorkDrive::ROOT_ID, 'many');
        for ($index = 0; $index < 120; $index++) {
            $this->fake->addFile($folder, sprintf('file-%03d.txt', $index));
        }

        $listing = iterator_to_array($this->adapter->listContents('many', false), false);

        self::assertCount(120, $listing);
        self::assertSame('many/file-119.txt', $listing[119]->path());
        self::assertSame(3, $this->fake->requestCount('GET', '#/' . $folder . '/files\?#'));
    }

    public function testListingAFolderWithExactlyOnePageHandlesTheEmptyNextPage(): void
    {
        $folder = $this->fake->addFolder(FakeWorkDrive::ROOT_ID, 'fifty');
        for ($index = 0; $index < 50; $index++) {
            $this->fake->addFile($folder, sprintf('file-%02d.txt', $index));
        }

        self::assertCount(50, iterator_to_array($this->adapter->listContents('fifty', false), false));
        self::assertSame(2, $this->fake->requestCount('GET', '#/' . $folder . '/files\?#'));
    }

    public function testFindingAFileInALargeFolderLooksBeyondTheFirstPage(): void
    {
        $folder = $this->fake->addFolder(FakeWorkDrive::ROOT_ID, 'many');
        for ($index = 0; $index < 75; $index++) {
            $this->fake->addFile($folder, sprintf('file-%03d.txt', $index), 'contents ' . $index);
        }

        self::assertSame('contents 74', $this->adapter->read('many/file-074.txt'));
    }

    public function testTrashedResourcesAreInvisible(): void
    {
        $this->fake->addFile(FakeWorkDrive::ROOT_ID, 'old.txt', 'old', '51');

        self::assertFalse($this->adapter->fileExists('old.txt'));
        self::assertSame([], iterator_to_array($this->adapter->listContents('', false), false));

        $this->adapter->write('old.txt', 'new', new Config());
        self::assertSame('new', $this->adapter->read('old.txt'));
    }

    public function testListingAMissingDirectoryIsEmpty(): void
    {
        self::assertSame([], iterator_to_array($this->adapter->listContents('missing', true), false));
    }

    public function testListingIncludesTheResourceId(): void
    {
        $id = $this->fake->addFile(FakeWorkDrive::ROOT_ID, 'a.txt');

        $listing = iterator_to_array($this->adapter->listContents('', false), false);

        self::assertSame($id, $listing[0]->extraMetadata()['id']);
    }

    // Deleting ----------------------------------------------------------------------------------------

    public function testDeleteMovesTheFileToTheTrash(): void
    {
        $this->adapter->write('a.txt', 'contents', new Config());
        $id = $this->fake->findActive(FakeWorkDrive::ROOT_ID, 'a.txt')['id'];

        $this->adapter->delete('a.txt');

        self::assertSame('51', $this->fake->nodes[$id]['status']);
        self::assertFalse($this->adapter->fileExists('a.txt'));
    }

    public function testDeleteRefusesDirectories(): void
    {
        $this->adapter->createDirectory('folder', new Config());

        $this->expectException(UnableToDeleteFile::class);

        $this->adapter->delete('folder');
    }

    public function testTheRootFolderCannotBeDeleted(): void
    {
        $this->expectException(UnableToDeleteDirectory::class);

        $this->adapter->deleteDirectory('');
    }

    // Moving and copying -----------------------------------------------------------------------------

    public function testMovingToAnotherFolderWithANewNameWhenTheSourceNameIsTaken(): void
    {
        $this->adapter->write('a/x.txt', 'from a', new Config());
        $this->adapter->write('b/x.txt', 'already in b', new Config());

        $this->adapter->move('a/x.txt', 'b/y.txt', new Config());

        self::assertFalse($this->adapter->fileExists('a/x.txt'));
        self::assertSame('from a', $this->adapter->read('b/y.txt'));
        self::assertSame('already in b', $this->adapter->read('b/x.txt'));
    }

    public function testMovingKeepsTheResourceId(): void
    {
        $this->adapter->write('a/x.txt', 'contents', new Config());
        $id = $this->fake->findActive($this->fake->findActive(FakeWorkDrive::ROOT_ID, 'a')['id'], 'x.txt')['id'];

        $this->adapter->move('a/x.txt', 'c/d/z.txt', new Config());

        $folder = $this->fake->findActive($this->fake->findActive(FakeWorkDrive::ROOT_ID, 'c')['id'], 'd');
        self::assertSame($id, $this->fake->findActive($folder['id'], 'z.txt')['id']);
    }

    public function testCopyingToAnotherFolderWithTheSameNameUsesServerSideCopy(): void
    {
        $this->adapter->write('a/x.txt', 'contents', new Config());

        $this->adapter->copy('a/x.txt', 'b/x.txt', new Config());

        self::assertSame(1, $this->fake->requestCount('POST', '#/copy$#'));
        self::assertCount(1, $this->fake->uploads);
        self::assertSame('contents', $this->adapter->read('b/x.txt'));
    }

    public function testCopyingToANewNameStreamsTheContent(): void
    {
        $this->adapter->write('a/x.txt', 'contents', new Config());

        $this->adapter->copy('a/x.txt', 'a/y.txt', new Config());

        self::assertSame(0, $this->fake->requestCount('POST', '#/copy$#'));
        self::assertSame('contents', $this->adapter->read('a/y.txt'));
        self::assertSame('contents', $this->adapter->read('a/x.txt'));
    }

    // Visibility --------------------------------------------------------------------------------------

    public function testPrivateVisibilityRemovesOnlyPublicShares(): void
    {
        $id = $this->fake->addFile(FakeWorkDrive::ROOT_ID, 'a.txt');
        $this->fake->share($id, 'publish');
        $this->fake->share($id, 'everyone');
        $this->fake->share($id, 'personal');
        $this->fake->share($id, 'teammembers');

        $this->adapter->setVisibility('a.txt', Visibility::PRIVATE);

        self::assertSame([$id . '-personal', $id . '-teammembers'], array_keys($this->fake->permissions));
        self::assertSame(Visibility::PRIVATE, $this->adapter->visibility('a.txt')->visibility());
    }

    public function testVisibilityIsPublicForEveryoneShares(): void
    {
        $id = $this->fake->addFile(FakeWorkDrive::ROOT_ID, 'a.txt');
        $this->fake->share($id, 'everyone');

        self::assertSame(Visibility::PUBLIC, $this->adapter->visibility('a.txt')->visibility());
    }

    public function testPublishingAnAlreadyPublishedFileDoesNotCreateASecondShare(): void
    {
        $this->adapter->write('a.txt', 'contents', new Config(['visibility' => Visibility::PUBLIC]));

        $this->adapter->setVisibility('a.txt', Visibility::PUBLIC);
        $this->adapter->write('a.txt', 'again', new Config(['visibility' => Visibility::PUBLIC]));

        self::assertSame(1, $this->fake->requestCount('POST', '#/api/v1/permissions$#'));
    }

    // Errors ------------------------------------------------------------------------------------------

    public function testTokenFailuresBecomeFlysystemExceptions(): void
    {
        $client = new class implements Client {
            public function generateAccessToken(): string
            {
                throw new \RuntimeException('token refresh failed');
            }
        };
        $adapter = new WorkDriveAdapter($client, FakeWorkDrive::ROOT_ID);

        try {
            $adapter->read('a.txt');
            self::fail('Expected the read to fail');
        } catch (UnableToReadFile $exception) {
            self::assertSame('token refresh failed', $exception->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
        }
    }

    public function testConnectionFailuresBecomeFlysystemExceptions(): void
    {
        self::replaceHttpFake(fn (Request $request) => Create::rejectionFor(
            new ConnectException('Connection refused', $request->toPsrRequest())
        ));

        $this->expectException(UnableToCheckExistence::class);

        $this->adapter->fileExists('a.txt');
    }

    public function testListingConnectionFailuresBecomeFlysystemExceptions(): void
    {
        self::replaceHttpFake(fn (Request $request) => Create::rejectionFor(
            new ConnectException('Connection refused', $request->toPsrRequest())
        ));

        $this->expectException(UnableToReadFile::class);

        iterator_to_array($this->adapter->listContents('', false));
    }

    public function testApiErrorsIncludeTheWorkDriveErrorCode(): void
    {
        self::replaceHttpFake(fn () => \Illuminate\Support\Facades\Http::response(
            ['errors' => [['id' => 'F000', 'title' => 'General exception']]],
            500
        ));

        $this->expectExceptionMessage('F000: General exception');

        $this->adapter->fileExists('a.txt');
    }

    public function testDownloadScopeErrorsExplainHowToReauthorize(): void
    {
        $this->fake->addFile(FakeWorkDrive::ROOT_ID, 'a.txt', 'contents');
        $fake = $this->fake;
        $responses = [
            new \GuzzleHttp\Psr7\Response(401, [], '', '1.1', 'INVALID_OAUTHSCOPE'),
            new \GuzzleHttp\Psr7\Response(402, [], '{"errors":[{"id":"F7004","title":"Invalid OAuth scope"}]}'),
            new \GuzzleHttp\Psr7\Response(401, [], '{"error":"INVALID_OAUTHSCOPE"}'),
            new \GuzzleHttp\Psr7\Response(401, [], '{"errors":[{"id":"INVALID_OAUTHSCOPE"}]}'),
        ];

        foreach ($responses as $response) {
            self::replaceHttpFake(fn (Request $request) => str_contains($request->url(), '/v1/workdrive/download/')
                ? Create::promiseFor($response)
                : $fake($request));

            try {
                $this->adapter->readStream('a.txt');
                self::fail('Expected the download to fail');
            } catch (UnableToReadFile $exception) {
                self::assertStringContainsString('WorkDrive.files.READ', $exception->getMessage());
                self::assertStringContainsString('ZohoFiles.files.READ', $exception->getMessage());
                self::assertStringContainsString('refresh token', $exception->getMessage());
            }
        }
    }

    public function testDownloadUnauthorizedWithoutScopeDetailsRemainsGeneric(): void
    {
        $this->fake->addFile(FakeWorkDrive::ROOT_ID, 'a.txt', 'contents');
        $fake = $this->fake;
        self::replaceHttpFake(fn (Request $request) => str_contains($request->url(), '/v1/workdrive/download/')
            ? \Illuminate\Support\Facades\Http::response('', 401)
            : $fake($request));

        $this->expectException(UnableToReadFile::class);
        $this->expectExceptionMessage('Unexpected response from WorkDrive (HTTP 401)');

        $this->adapter->readStream('a.txt');
    }

    private function unknownSizeStream(string $contents): StreamInterface
    {
        $offset = 0;

        return new FnStream([
            'getSize' => fn () => null,
            'isSeekable' => fn () => false,
            'eof' => function () use (&$offset, $contents) {
                return $offset >= strlen($contents);
            },
            'read' => function (int $length) use (&$offset, $contents) {
                $chunk = substr($contents, $offset, $length);
                $offset += strlen($chunk);

                return $chunk;
            },
        ]);
    }

    private function useCachedTestToken(): void
    {
        Facade::getFacadeApplication()->instance('cache', new class {
            public function get(string $key): string
            {
                return 'test-access-token';
            }
        });
    }
}

class SmallLimitWorkDriveAdapter extends WorkDriveAdapter
{
    protected function multipartUploadLimit(): int
    {
        return 4;
    }
}
