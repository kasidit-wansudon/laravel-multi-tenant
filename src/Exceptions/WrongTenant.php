<?php

namespace OakStack\Tenancy\Exceptions;

use LogicException;

class WrongTenant extends LogicException
{
    public function __construct(string $model)
    {
        parent::__construct("This $model belongs to another tenant.");
    }
}
