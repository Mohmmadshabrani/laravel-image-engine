<?php

namespace Shabrani\ImageEngine\Enums;

enum MediaStatus: string
{
    /** Row exists, bytes are on their way. */
    case Pending = 'pending';

    /** Stored object verified (size, part checksums, magic bytes); variants not made yet. */
    case Uploaded = 'uploaded';

    /** Variants made. */
    case Ready = 'ready';

    /** Content failed a check; the stored object was deleted. */
    case Rejected = 'rejected';

    /** Variant job gave up; the original is kept. */
    case Failed = 'failed';

    public function isClaimable(): bool
    {
        return $this === self::Uploaded || $this === self::Ready;
    }
}
