<?php

namespace Joytekmotion\Zoho\Workdrive;

use RuntimeException;

/**
 * A failed WorkDrive API call. The adapter's public methods convert it into the matching
 * Flysystem exception, with this exception as the previous one.
 */
class WorkDriveException extends RuntimeException
{
}
