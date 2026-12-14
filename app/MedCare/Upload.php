<?php
declare(strict_types=1);

namespace MedCare;

/** A file sent with a form, after checking that it arrived completely. */
final class Upload
{
    private function __construct(public readonly string $name, private string $temporaryFile)
    {
    }

    /** True when the user chose a file. */
    public static function isSent(string $field): bool
    {
        return ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    public static function receive(string $field, int $maxMegabytes): self
    {
        $sent = $_FILES[$field] ?? [];
        $code = $sent['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($code === UPLOAD_ERR_NO_FILE || !is_int($code)) {
            throw new ValidationError('Please choose a file.');
        }
        if (in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                || $sent['size'] > $maxMegabytes * 1024 * 1024) {
            throw new ValidationError("The file is too large. The limit is $maxMegabytes MB.");
        }
        if ($code !== UPLOAD_ERR_OK) {
            throw new ValidationError('The file could not be uploaded. Please try again.');
        }
        $name = mb_scrub($sent['name'], 'UTF-8');
        return new self(mb_substr(basename(str_replace('\\', '/', $name)), -200), $sent['tmp_name']);
    }

    /** File type in lower case, without the dot. */
    public function type(): string
    {
        return strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
    }

    public function firstBytes(int $count): string
    {
        return (string) file_get_contents($this->temporaryFile, length: $count);
    }

    public function moveTo(string $file): void
    {
        if (!move_uploaded_file($this->temporaryFile, $file)) {
            throw new ValidationError('The file could not be uploaded. Please try again.');
        }
    }
}
