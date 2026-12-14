<?php
declare(strict_types=1);

namespace StretchEffect\Payments;

/** The provider could not be reached, or answered with an error. The message never contains the provider's body or any key. */
final class PaystackException extends \RuntimeException
{
    /** @param int $httpStatus 0 when no answer arrived (network) */
    public function __construct(string $message, public readonly int $httpStatus = 0)
    {
        parent::__construct($message);
    }
}
