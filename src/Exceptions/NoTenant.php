<?php

namespace OakStack\Tenancy\Exceptions;

use LogicException;

class NoTenant extends LogicException
{
    protected $message = 'This needs an active tenant. Is the "tenant" middleware missing?';
}
