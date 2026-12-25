<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Отправить сейчас нельзя по причине, не связанной с получателем: лимит или отключённый аккаунт.
 * Получатель остаётся в очереди, попытка не засчитывается.
 */
class MessengerDeferredException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
