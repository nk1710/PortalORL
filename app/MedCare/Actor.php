<?php
declare(strict_types=1);

namespace MedCare;

/** The logged-in user on whose behalf a service runs. */
final class Actor
{
    public function __construct(public readonly int $id, public readonly string $username)
    {
    }
}
