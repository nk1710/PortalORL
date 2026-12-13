<?php
/** Loaded by every request: class loading, time zone and error settings. */
declare(strict_types=1);

// Bills, reports and the financial year use Indian time, wherever the server is.
date_default_timezone_set('Asia/Kolkata');
mb_internal_encoding('UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

const PORTAL_ROOT = __DIR__ . '/..';

// app/Portal/Kernel.php holds Portal\Kernel, app/MedCare/Db.php holds MedCare\Db.
spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/' . str_replace('\\', '/', $class) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// A warning is a bug. Stop instead of going on with wrong data.
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

require __DIR__ . '/helpers.php';
