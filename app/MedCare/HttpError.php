<?php
declare(strict_types=1);

namespace MedCare;

/** Stops a request with an HTTP status and a message for the user. */
final class HttpError extends \Exception
{
    public function __construct(public readonly int $status, public readonly string $title, string $message)
    {
        parent::__construct($message);
    }

    public static function notAllowed(): self
    {
        return new self(403, 'Not allowed', 'Your account may not open this page or do this action.');
    }

    public static function notFound(): self
    {
        return new self(404, 'Not found', 'This page or record does not exist.');
    }
}
