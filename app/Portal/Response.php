<?php
declare(strict_types=1);

namespace Portal;

final class Response
{
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = ['Content-Type' => 'text/html; charset=utf-8'],
        public string $file = '',
        public bool $deleteFile = false,
    ) {
    }

    public static function redirect(string $path): self
    {
        return new self('', 303, ['Location' => $path]);
    }

    public static function json(array $data, int $status = 200): self
    {
        return new self(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $status,
            ['Content-Type' => 'application/json; charset=utf-8']);
    }

    /** Sends a file as a download. */
    public static function download(string $file, string $name, string $type, bool $delete = false): self
    {
        return new self('', 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . '"',
            'Content-Length' => (string) filesize($file),
        ], $file, $delete);
    }

    /** Shows a file in the browser, such as a photo. */
    public static function inline(string $file, string $type): self
    {
        return new self('', 200, ['Content-Type' => $type, 'Content-Disposition' => 'inline',
            'Content-Length' => (string) filesize($file)], $file);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers + self::securityHeaders() as $name => $value) {
            header("$name: $value");
        }
        if ($this->file === '') {
            echo $this->body;
            return;
        }
        while (ob_get_level()) {
            ob_end_clean();
        }
        readfile($this->file);
        if ($this->deleteFile) {
            @unlink($this->file);
        }
    }

    private static function securityHeaders(): array
    {
        $headers = [
            // Only files of this site may run. Text that somebody types can never become a script.
            'Content-Security-Policy' => "default-src 'self'; style-src 'self' 'unsafe-inline'; "
                . "img-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'self'; "
                . "frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ];
        if (Request::isHttps()) {
            $headers['Strict-Transport-Security'] = 'max-age=15552000';
        }
        return $headers;
    }
}
