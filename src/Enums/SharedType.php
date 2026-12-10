<?php

declare(strict_types=1);

namespace Joytekmotion\Zoho\Workdrive\Enums;

/**
 * The share types of a WorkDrive permission (the "shared_type" attribute) that the adapter uses.
 */
enum SharedType: string
{
    /** Published to the internet. */
    case Publish = 'publish';

    /** Shared with everyone in the organization or on the internet. */
    case Everyone = 'everyone';

    /**
     * Whether the share type exposes a resource to anyone on the internet.
     */
    public function isPublic(): bool
    {
        return match ($this) {
            self::Publish, self::Everyone => true,
        };
    }
}
