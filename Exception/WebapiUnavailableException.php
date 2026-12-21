<?php

declare(strict_types=1);

namespace BlueMedia\BluePayment\Exception;

use RuntimeException;
use Throwable;

class WebapiUnavailableException extends RuntimeException
{
    /** @var string */
    private $confirmationXml;

    public function __construct(
        string $message = 'Autopay WebAPI verification is temporarily unavailable.',
        string $confirmationXml = '',
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
        $this->confirmationXml = $confirmationXml;
    }

    public function getConfirmationXml(): string
    {
        return $this->confirmationXml;
    }
}
