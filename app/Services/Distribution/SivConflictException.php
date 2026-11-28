<?php

namespace App\Services\Distribution;

use RuntimeException;

/**
 * Raised when a Supply Input Volumes month was changed (or voided) by someone else after the editor opened it: the edit carries
 * the `lock_version` it opened, and a newer one is never overwritten silently.
 */
class SivConflictException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This month was changed by someone else since you opened it. Close the edit, look at the new figures and try again.');
    }
}
