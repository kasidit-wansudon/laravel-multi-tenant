<?php

namespace OakStack\Tenancy\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** 404 on the web, an ordinary exception everywhere else. */
class TenantNotFound extends NotFoundHttpException
{
    public function __construct(string $name)
    {
        parent::__construct("There is no tenant \"$name\".");
    }
}
