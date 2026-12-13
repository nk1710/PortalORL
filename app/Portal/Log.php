<?php
declare(strict_types=1);

namespace Portal;

/** Log file. Form data is never logged, so PINs and passwords stay out. */
final class Log
{
    private const MAX_BYTES = 1_000_000;

    public static function info(string $text): void
    {
        self::write('INFO', $text);
    }

    public static function warning(string $text): void
    {
        self::write('WARNING', $text);
    }

    public static function error(\Throwable $error): void
    {
        $trace = array_map(
            static fn (array $step): string => ($step['file'] ?? '?') . ':' . ($step['line'] ?? '?'),
            $error->getTrace()
        );
        self::write('ERROR', get_class($error) . ': ' . $error->getMessage() . ' at '
            . $error->getFile() . ':' . $error->getLine() . ' < ' . implode(' < ', $trace));
    }

    private static function write(string $level, string $text): void
    {
        $line = date('Y-m-d H:i:s') . " $level " . str_replace(["\r", "\n"], ' ', $text) . "\n";
        try {
            $file = Paths::folder('logs') . '/portal.log';
            if (is_file($file) && filesize($file) > self::MAX_BYTES) {
                @rename($file, $file . '.1');
            }
            file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            error_log($line);
        }
    }
}
