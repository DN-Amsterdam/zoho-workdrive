<?php

declare(strict_types=1);

namespace Joytekmotion\Zoho\Workdrive\Enums;

/**
 * JSON:API resource types of WorkDrive request bodies.
 */
enum ResourceType: string
{
    case Files = 'files';
    case Permissions = 'permissions';
}
