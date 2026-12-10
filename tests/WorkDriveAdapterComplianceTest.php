<?php

namespace Joytekmotion\Zoho\Workdrive\Tests;

use Joytekmotion\Zoho\Workdrive\Tests\Support\UsesFakeWorkDrive;
use Joytekmotion\Zoho\Workdrive\Tests\Support\FakeWorkDrive;
use Joytekmotion\Zoho\Workdrive\WorkDriveAdapter;
use League\Flysystem\AdapterTestUtilities\FilesystemAdapterTestCase;
use League\Flysystem\FilesystemAdapter;

/**
 * Runs Flysystem's shared adapter test suite (the same contract the S3 adapter is tested against)
 * against the in-memory WorkDrive fake.
 */
final class WorkDriveAdapterComplianceTest extends FilesystemAdapterTestCase
{
    use UsesFakeWorkDrive;

    protected function setUp(): void
    {
        self::bootFakeWorkDrive();
        parent::setUp();
    }

    protected static function createFilesystemAdapter(): FilesystemAdapter
    {
        return new WorkDriveAdapter(self::fakeClient(), FakeWorkDrive::ROOT_ID);
    }
}
