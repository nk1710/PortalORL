<?php
declare(strict_types=1);

namespace MedCare;

use Portal\Request;

/** Reads typed values from a form and collects all errors at once. */
final class FormReader
{
    /** @var list<string> */
    public array $errors = [];

    /** @param array|null $data values of a JSON request, or null for the submitted form */
    public function __construct(private ?array $data = null)
    {
    }

    private function raw(string $name): string
    {
        return Validation::trim($this->data === null
            ? Request::form($name) : Validation::string($this->data[$name] ?? null));
    }

    public function text(string $name, string $label, bool $required = false, int $maxLength = 200): string
    {
        $value = Validation::squash($this->raw($name));
        if ($required && $value === '') {
            $this->errors[] = "$label is required.";
        } elseif (mb_strlen($value) > $maxLength) {
            $this->errors[] = "$label must be at most $maxLength characters.";
        }
        return $value;
    }

    /** Runs a parser of Validation. Returns null when the value is empty or invalid. */
    public function parsed(string $name, string $label, callable $parser, bool $required = true,
                           mixed ...$options): mixed
    {
        $raw = $this->raw($name);
        if ($raw === '') {
            if ($required) {
                $this->errors[] = "$label is required.";
            }
            return null;
        }
        try {
            return $parser($raw, ...$options);
        } catch (BadValue $error) {
            $this->errors[] = "$label {$error->getMessage()}.";
            return null;
        }
    }

    public function money(string $name, string $label, bool $required = true, bool $allowZero = false): ?int
    {
        return $this->parsed($name, $label, Validation::money(...), $required, $allowZero);
    }

    public function int(string $name, string $label, bool $required = true, int $minimum = 0): ?int
    {
        return $this->parsed($name, $label, Validation::int(...), $required, $minimum);
    }

    public function rate(string $name, string $label, bool $required = true): ?int
    {
        return $this->parsed($name, $label, Validation::rate(...), $required);
    }

    public function choice(string $name, string $label, array $options): string
    {
        $value = $this->raw($name);
        if (!in_array($value, $options, true)) {
            $this->errors[] = "$label is not valid.";
        }
        return $value;
    }

    /** Throws when any value read so far was invalid. */
    public function check(): void
    {
        if ($this->errors) {
            throw new ValidationError($this->errors);
        }
    }
}
