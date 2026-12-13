<?php
declare(strict_types=1);

namespace MedCare;

use Portal\Request;

/** One page of a long list. */
final class Page
{
    public const SIZE = 50;
    public readonly int $count;
    public readonly int $number;
    public array $items = [];

    private function __construct(public readonly int $total)
    {
        $this->count = max(1, intdiv($total + self::SIZE - 1, self::SIZE));
        $this->number = max(1, min((int) Request::query('page', '1'), $this->count));
    }

    /** @param array{string, array} $query SQL and parameters */
    public static function ofQuery(Db $db, array $query): self
    {
        [$sql, $params] = $query;
        $page = new self((int) $db->value("SELECT COUNT(*) FROM ($sql)", $params));
        $page->items = $db->all("$sql LIMIT ? OFFSET ?", [...$params, self::SIZE, $page->offset()]);
        return $page;
    }

    public static function ofList(array $rows): self
    {
        $page = new self(count($rows));
        $page->items = array_slice($rows, $page->offset(), self::SIZE);
        return $page;
    }

    private function offset(): int
    {
        return ($this->number - 1) * self::SIZE;
    }

    /** Address of another page of the current list, keeping the filters. */
    public static function url(int $number): string
    {
        return Request::path() . '?' . http_build_query(['page' => $number] + $_GET);
    }
}
