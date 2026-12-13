<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\SimilarCustomerWarning;
use MedCare\Validation;
use MedCare\ValidationError;

/** Customers. A phone number, when given, identifies a customer. */
final class Customers
{
    /** Adds a customer. $confirmed means the user has seen the same-name warning. */
    public static function create(Db $db, string $name, string $phone = '', string $address = '',
                                  bool $confirmed = false): int
    {
        [$name, $address] = [Validation::squash($name), Validation::trim($address)];
        $errors = [];
        if ($name === '') {
            $errors[] = 'Customer name is required.';
        }
        if (mb_strlen($name) > 100) {
            $errors[] = 'Customer name must be at most 100 characters.';
        }
        if (mb_strlen($address) > 300) {
            $errors[] = 'Address must be at most 300 characters.';
        }
        $number = null;
        if (trim($phone) !== '') {
            try {
                $number = Validation::phone($phone);
            } catch (BadValue $error) {
                $errors[] = "Phone {$error->getMessage()}.";
            }
        }
        if ($errors) {
            throw new ValidationError($errors);
        }
        return $db->transaction(static function () use ($db, $name, $number, $address, $confirmed): int {
            $owner = $number === null ? null : $db->value('SELECT name FROM customers WHERE phone = ?', [$number]);
            if ($owner !== null) {
                throw new ValidationError("Phone $number already belongs to $owner. "
                    . 'Please search for this customer instead.');
            }
            $same = $confirmed ? [] : $db->all('SELECT phone FROM customers WHERE name = ? LIMIT 5', [$name]);
            if ($same) {
                $phones = implode(', ', array_map(
                    static fn (array $row): string => $row['phone'] ?: 'no phone', $same));
                throw new SimilarCustomerWarning("A customer named $name already exists ($phones). "
                    . 'Save again to add a new customer with the same name.');
            }
            return $db->insert('customers', ['name' => $name, 'phone' => $number, 'address' => $address,
                'created_at' => Clock::timestamp()]);
        });
    }

    public static function get(Db $db, int $id): array
    {
        return $db->row('SELECT * FROM customers WHERE id = ?', [$id])
            ?? throw new NotFoundError('Customer not found.');
    }

    public static function search(string $text = ''): array
    {
        $sql = 'SELECT * FROM customers';
        $params = [];
        if ($text !== '') {
            $sql .= " WHERE name LIKE ? ESCAPE '\\' OR phone LIKE ? ESCAPE '\\'";
            $params = [Db::like($text), Db::like($text)];
        }
        return ["$sql ORDER BY name, id", $params];
    }
}
