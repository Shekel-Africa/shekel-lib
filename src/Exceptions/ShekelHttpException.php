<?php

namespace Shekel\ShekelLib\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * An HTTP exception that also carries the machine-readable `code` of an upstream refusal
 * (e.g. authentication-api's 403 `email_unverified`), so the middleware can return it.
 */
class ShekelHttpException extends HttpException
{
    public function __construct(int $statusCode, string $message = '', private ?string $errorCode = null, ?Throwable $previous = null)
    {
        parent::__construct($statusCode, $message, $previous);
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
}
