<?php
declare(strict_types=1);

namespace Portal;

/**
 * Where data lives. It is kept outside the website folder, so that nobody can
 * download it and a new version of the code never touches it.
 */
final class Paths
{
    public static function data(): string
    {
        static $root = null;
        if ($root === null) {
            $override = getenv('PORTAL_DATA_DIR');
            $root = $override !== false && $override !== ''
                ? rtrim(str_replace('\\', '/', $override), '/')
                : self::outside(str_replace('\\', '/', (string) realpath(PORTAL_ROOT))) . '/portal-data';
        }
        return $root;
    }

    /**
     * The folder above the website. A subdomain can be a folder inside the
     * public_html of the main website, so the first public_html of the path counts.
     */
    public static function outside(string $site): string
    {
        $position = strpos($site . '/', '/public_html/');
        return $position === false ? dirname($site) : substr($site, 0, $position);
    }

    /** Returns the path of a folder below the data folder and creates it if needed. */
    public static function folder(string $name = ''): string
    {
        $root = self::data();
        $path = $name === '' ? $root : "$root/$name";
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new SetupProblem("The data folder cannot be created: $path");
        }
        if (!is_file("$root/.htaccess")) {
            @file_put_contents("$root/.htaccess", "Require all denied\n");
        }
        return $path;
    }
}
