<?php

declare(strict_types=1);

namespace PayCrypto\Client;

use RuntimeException;

final class PayCryptoApiException extends RuntimeException
{
    public function __construct(string $message, int $statusCode, private mixed $responseBody)
    {
        parent::__construct($message, $statusCode);
    }

    public function getStatusCode(): int
    {
        return $this->getCode();
    }

    public function getResponseBody(): mixed
    {
        return $this->responseBody;
    }
}
