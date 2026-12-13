<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Provider;

/**
 * The provider refused a request or could not be reached. `errorCode` is the provider's stable error code when it
 * answered; `retryable` says whether trying again later can help (an outage, a timeout). Providers extend it with
 * their own exception; the message is for developers, and a product maps `errorCode` to its own sentences.
 */
class BillingProviderException extends \RuntimeException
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

    /** A refusal the person can act on (as opposed to the provider being down). */
    public function isRefusal(): bool
    {
        return null !== $this->httpStatus && $this->httpStatus >= 400 && $this->httpStatus < 500;
    }
}
