<?php

declare(strict_types=1);

namespace Joytekmotion\Zoho\Workdrive\Enums;

/**
 * The status of a WorkDrive resource (the "status" attribute of a file or folder).
 */
enum ResourceStatus: string
{
    case Active = '1';
    case Trashed = '51';
    case Deleted = '61';

    /**
     * Whether the resource is in the trash or permanently deleted.
     */
    public function isInactive(): bool
    {
        return $this !== self::Active;
    }
}
