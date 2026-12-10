<?php

declare(strict_types=1);

namespace Joytekmotion\Zoho\Workdrive\Enums;

/**
 * WorkDrive API error codes (the "id" of an entry in the "errors" array).
 */
enum ErrorCode: string
{
    /** Invalid resource id, or the resource does not exist. */
    case InvalidResourceId = 'R004';

    /** The resource is not active, for example because it is in the trash. */
    case ResourceNotActive = 'R009';

    /**
     * Whether the error means that the requested resource is not available.
     */
    public function isNotFound(): bool
    {
        return match ($this) {
            self::InvalidResourceId, self::ResourceNotActive => true,
        };
    }
}
