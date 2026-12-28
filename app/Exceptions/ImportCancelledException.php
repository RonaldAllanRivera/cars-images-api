<?php

namespace App\Exceptions;

use RuntimeException;

class ImportCancelledException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This import was cancelled, so it can no longer run.');
    }
}
