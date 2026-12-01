<?php

namespace App\Enums;

enum OrderStatus: string
{
    /** Recorded, the provider hasn't confirmed the generation yet (or the call got no response). */
    case Pending = 'pending';

    /** The provider accepted the generation request; the image is being generated. */
    case Submitted = 'submitted';

    /** The image was generated. */
    case Completed = 'completed';

    /** The provider accepted the request but the generation failed (not billed). */
    case Failed = 'failed';

    /** The provider rejected the request (nothing was created or billed). */
    case Rejected = 'rejected';

    /**
     * Orders that count as "already sent": a new order with the same data would be a duplicate.
     * Rejected and failed orders don't count, so the same request can be tried again.
     *
     * @return list<self>
     */
    public static function active(): array
    {
        return [self::Pending, self::Submitted, self::Completed];
    }
}
