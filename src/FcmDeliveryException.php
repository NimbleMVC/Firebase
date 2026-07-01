<?php

namespace NimblePHP\Firebase;

use RuntimeException;
use Throwable;

class FcmDeliveryException extends RuntimeException
{

    /**
     * @param string $message
     * @param bool $invalidToken whether the failure was caused by an invalid/expired device token
     * @param array $responseData decoded FCM response payload, if any
     * @param int $code
     * @param Throwable|null $previous
     */
    public function __construct(
        string $message,
        protected bool $invalidToken = false,
        protected array $responseData = [],
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The device token should be deactivated (unregistered / not found / invalid)
     * @return bool
     */
    public function isInvalidToken(): bool
    {
        return $this->invalidToken;
    }

    /**
     * Decoded FCM response payload
     * @return array
     */
    public function getResponseData(): array
    {
        return $this->responseData;
    }

}
