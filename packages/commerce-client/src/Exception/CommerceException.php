<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Exception;

/**
 * The ERP refused a request or could not be reached. `errorCode` is the ERP's stable error code when it answered
 * (`change_pending`, `plan_not_sold`, `not_active`, `payment_declined`…); `retryable` says whether trying again later
 * can help. The message is the ERP's, written for developers: a product maps `errorCode` to its own sentences.
 */
final class CommerceException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $errorCode = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $retryable = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** A refusal the person can act on (as opposed to the ERP being down). */
    public function isRefusal(): bool
    {
        return null !== $this->httpStatus && $this->httpStatus >= 400 && $this->httpStatus < 500;
    }
}
