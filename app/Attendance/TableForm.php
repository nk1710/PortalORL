<?php
declare(strict_types=1);

namespace Attendance;

use MedCare\BadValue;
use MedCare\Validation;
use MedCare\ValidationError;
use Portal\Request;

/**
 * The form of a table with fields such as "off[12]", where 12 is the id of an employee.
 *
 * It remembers what its fields showed when the page was opened. Only fields that differ from that are saved, so an old
 * page cannot undo what somebody else has changed in the meantime. After a mistake, the fields show what was typed.
 */
final class TableForm
{
    /** @var array<string, array<int, string>> field => employee id => text */
    private array $shown = [];

    /** The text of a field, ready for its attribute "value". */
    public function value(string $field, int $id, string $value): string
    {
        $this->shown[$field][$id] = $value;
        return e(is_string($_POST[$field][$id] ?? null) ? $_POST[$field][$id] : $value);
    }

    /** The attribute "checked" of a box such as "pf[]", which has the id as its value. */
    public function ticked(string $field, int $id, bool $isOn): string
    {
        $this->shown[$field][$id] = $isOn ? '1' : '';
        return checked(Request::has('complete') ? in_array((string) $id, Request::formList($field), true) : $isOn);
    }

    /** The last fields of the form. PHP cuts off forms with very many fields without a word, so "complete" must be the end. */
    public function end(): string
    {
        $shown = $this->shown;
        foreach (self::shown() as $field => $texts) {
            $shown[$field] = $texts + ($shown[$field] ?? []);
        }
        return '<input type="hidden" name="shown" value="' . e(json_encode($shown, JSON_THROW_ON_ERROR)) . '">'
            . '<input type="hidden" name="complete" value="1">';
    }

    /** @return array<string, array<int, string>> what the fields of the sent form showed at first */
    private static function shown(): array
    {
        $shown = json_decode(Request::form('shown'), true);
        return is_array($shown) ? array_filter($shown, is_array(...)) : [];
    }

    private static function requireComplete(): void
    {
        if (!Request::has('complete')) {
            throw new ValidationError('The table is too long to be saved at once. Please choose a branch or a department first.');
        }
    }

    /**
     * Reads the numbers of a column that were changed.
     *
     * @param array<int, string> $names employee id => name; other ids are ignored
     * @param callable $parser throws BadValue
     * @return array<int, int|null> employee id => number, or null for an empty field
     */
    public static function numbers(string $field, array $names, string $label, callable $parser): array
    {
        self::requireComplete();
        $shown = self::shown()[$field] ?? [];
        $values = $errors = [];
        foreach (is_array($_POST[$field] ?? null) ? $_POST[$field] : [] as $id => $value) {
            if (!isset($names[$id]) || !is_string($value) || ($value = Validation::trim($value)) === ($shown[$id] ?? null)) {
                continue;
            }
            try {
                $values[$id] = $value === '' ? null : $parser($value);
            } catch (BadValue $error) {
                $errors[] = "{$names[$id]}: $label {$error->getMessage()}.";
            }
        }
        return $errors ? throw new ValidationError($errors) : $values;
    }

    /** @return array<int, bool> employee id => new state of the boxes of a column that were changed */
    public static function ticks(string $field): array
    {
        self::requireComplete();
        $ticked = Request::formList($field);
        $changed = [];
        foreach (self::shown()[$field] ?? [] as $id => $was) {
            $isOn = in_array((string) $id, $ticked, true);
            if ($isOn !== ($was !== '')) {
                $changed[$id] = $isOn;
            }
        }
        return $changed;
    }
}
