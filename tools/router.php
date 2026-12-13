<?php
/** For PHP's built-in server: the same rules as .htaccess. Used only on your own computer. */
declare(strict_types=1);

$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (str_starts_with($path, '/assets/') && !str_contains($path, '..') && is_file(__DIR__ . "/..$path")) {
    return false; // the server sends the file itself
}
require __DIR__ . '/../index.php';
