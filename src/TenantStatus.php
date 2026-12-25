<?php

namespace OakStack\Tenancy;

enum TenantStatus: string
{
    /** Registered, the database is not ready yet. */
    case Pending = 'pending';

    case Active = 'active';

    /** Locked out for now: requests are refused, everything else goes on. */
    case Suspended = 'suspended';

    /** Gone for the outside. The database is kept and the subdomain is not given to anybody else. */
    case Cancelled = 'cancelled';
}
