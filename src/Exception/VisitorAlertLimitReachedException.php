<?php

namespace App\Exception;

class VisitorAlertLimitReachedException extends \RuntimeException
{
    public function __construct(int $limit)
    {
        parent::__construct("This address already has {$limit} active alerts. Delete one or wait until one expires.");
    }
}
