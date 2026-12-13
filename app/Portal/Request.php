<?php
declare(strict_types=1);

namespace Portal;

/** The current request, with all text checked to be valid UTF-8. */
final class Request
{
    private static ?array $json = null;

    public static function method(): string
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        return $method === 'HEAD' ? 'GET' : $method;
    }

    public static function path(): string
    {
        $path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0]);
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    public static function isHttps(): bool
    {
        return in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    public static function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    public static function query(string $name, string $default = ''): string
    {
        return self::text($_GET[$name] ?? $default);
    }

    public static function form(string $name, string $default = ''): string
    {
        return self::text($_POST[$name] ?? $default);
    }

    public static function has(string $name): bool
    {
        return isset($_POST[$name]);
    }

    /** @return list<string> */
    public static function formList(string $name): array
    {
        $values = $_POST[$name] ?? [];
        return is_array($values) ? array_values(array_map(self::text(...), $values)) : [];
    }

    public static function isJson(): bool
    {
        return str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json');
    }

    public static function wantsJson(): bool
    {
        return self::isJson() || ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
    }

    /** The JSON body, or null when it is not an object. */
    public static function json(): ?array
    {
        if (self::$json === null) {
            $data = self::isJson()
                ? json_decode((string) file_get_contents('php://input'), true, 32, JSON_BIGINT_AS_STRING)
                : null;
            if (!is_array($data) || ($data !== [] && array_is_list($data))) {
                return null;
            }
            self::$json = $data;
        }
        return self::$json;
    }

    /** True when the body was larger than the server allows, so PHP threw it away. */
    public static function isTooLarge(): bool
    {
        return self::method() === 'POST' && !$_POST && !$_FILES && !self::isJson()
            && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1_000_000;
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
