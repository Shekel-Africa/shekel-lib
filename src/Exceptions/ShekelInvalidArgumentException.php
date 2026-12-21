<?php

namespace Shekel\ShekelLib\Exceptions;

use Throwable;

class ShekelInvalidArgumentException extends \InvalidArgumentException
{
    /**
     * @param string|null $errorCode machine-readable `code` of the upstream refusal, when it sent one
     */
    public function __construct(
        string $message = "",
        int $code = 0,
        ?Throwable $previous = null,
        private ?string $errorCode = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
}
