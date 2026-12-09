<?php

namespace App\Security;

use RuntimeException;

class BlockedTargetException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Target blocked: {$reason}");
    }
}
