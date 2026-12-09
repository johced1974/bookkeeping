<?php
declare(strict_types=1);

namespace App\Core;

/** A user-facing validation error. $messageKey is an i18n key. */
class ValidationException extends \RuntimeException
{
    public function __construct(public readonly string $messageKey, public readonly array $params = [])
    {
        parent::__construct($messageKey);
    }

    public function translated(): string
    {
        return I18n::get($this->messageKey, $this->params);
    }
}
