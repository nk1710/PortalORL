<?php
declare(strict_types=1);

namespace MedCare;

/** A business rule stopped the action. The messages are safe and useful to show. */
class AppError extends \Exception
{
    /** @var list<string> */
    public readonly array $errors;

    public function __construct(string|array $errors)
    {
        $this->errors = array_values((array) $errors);
        parent::__construct(implode(' ', $this->errors));
    }
}
