<?php

namespace App\Services\Parser;

use RuntimeException;

class ParserMessengerException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $apiCode = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
