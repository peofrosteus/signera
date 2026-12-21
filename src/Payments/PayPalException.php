<?php
declare(strict_types=1);

namespace Signera\Payments;

final class PayPalException extends \RuntimeException
{
    /**
     * @param bool $unknownOutcome true vid timeout, nätverksfel och 5xx: PayPal kan ha utfört anropet.
     */
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly string $errorName = '',
        public readonly string $debugId = '',
        public readonly bool $unknownOutcome = false,
    ) {
        parent::__construct($message);
    }
}
