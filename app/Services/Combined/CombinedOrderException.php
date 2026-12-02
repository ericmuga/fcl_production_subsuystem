<?php

namespace App\Services\Combined;

/** A message for the operator. $confirmable: the same action goes through once they confirm it. */
class CombinedOrderException extends \RuntimeException
{
    public $confirmable;

    public function __construct(string $message, bool $confirmable = false)
    {
        parent::__construct($message);
        $this->confirmable = $confirmable;
    }
}
