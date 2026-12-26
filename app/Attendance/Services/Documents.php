<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Services\CashBook;
use MedCare\Upload;
use MedCare\ValidationError;
use Portal\Paths;

/** Photos and documents of an employee, such as an ID card. Only admins can see them. */
final class Documents
{
    public const PHOTO = 'PHOTO';
    public const KINDS = [self::PHOTO => 'Photo', 'AADHAAR' => 'Aadhaar card', 'PAN' => 'PAN card',
        'BANK' => 'Bank passbook or cheque', 'EDUCATION' => 'Education certificate', 'REGISTRATION' => 'Registration (council)',
        'EXPERIENCE' => 'Experience letter', 'OFFER' => 'Offer or joining letter', 'RESUME' => 'Resume', 'OTHER' => 'Other document'];
    public const MAX_MB = 8;
    private const TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'];

    /** @return list<array> newest first, each with its type such as "jpg" */
    public static function of(Db $db, int $employeeId): array
    {
        return array_map(self::withType(...),
            $db->all('SELECT * FROM documents WHERE employee_id = ? ORDER BY id DESC', [$employeeId]));
    }

    public static function get(Db $db, int $id): array
    {
        $document = $db->row('SELECT d.*, e.code, e.name FROM documents d JOIN employees e ON e.id = d.employee_id WHERE d.id = ?',
            [$id]) ?? throw new NotFoundError('Document not found.');
        return self::withType($document);
    }

    private static function withType(array $document): array
    {
        return $document + ['type' => pathinfo($document['file'], PATHINFO_EXTENSION)];
    }

    /** @return array{string, string} path and content type */
    public static function file(array $document): array
    {
        $path = self::path($document['file']);
        return is_file($path) ? [$path, self::TYPES[$document['type']]] : throw new NotFoundError('The file of this document is missing.');
    }

    private static function path(string $file): string
    {
        return Paths::folder('attendance/documents') . "/$file";
    }

    /**
     * Saves uploaded files as documents of an employee. When one of them is not possible, none is saved.
     *
     * @param list<Upload> $uploads
     */
    public static function add(Db $db, Actor $actor, int $employeeId, string $kind, string $note, array $uploads): void
    {
        if (!isset(self::KINDS[$kind])) {
            throw new ValidationError('Please choose what kind of document it is.');
        }
        $employee = Employees::get($db, $employeeId);
        $types = [];
        foreach ($uploads as $upload) {
            // The type by the first bytes, because the name of the file can be wrong.
            $types[] = $type = CashBook::proofType($upload->firstBytes(16));
            if ($type === null || ($kind === self::PHOTO && $type === 'pdf')) {
                throw new ValidationError("\"$upload->name\" cannot be used. Please choose a photo (JPG, PNG, WEBP)"
                    . ($kind === self::PHOTO ? '.' : ' or a PDF.'));
            }
        }
        $saved = [];
        try {
            $db->transaction(static function () use ($db, $actor, $employee, $kind, $note, $uploads, $types, &$saved): void {
                foreach ($uploads as $index => $upload) {
                    $file = bin2hex(random_bytes(16)) . ".$types[$index]";
                    $saved[] = self::path($file);
                    $upload->moveTo(self::path($file));
                    $id = $db->insert('documents', ['employee_id' => $employee['id'], 'kind' => $kind, 'note' => $note,
                        'file' => $file, 'size' => (int) filesize(self::path($file)), 'username' => $actor->username,
                        'created_at' => Clock::timestamp()]);
                    Audit::record($db, $actor, 'CREATE', 'document', $id,
                        new: ['employee' => $employee['code'], 'kind' => self::KINDS[$kind], 'note' => $note]);
                }
            });
        } catch (\Throwable $error) {
            array_map(static fn (string $path): bool => is_file($path) && unlink($path), $saved);
            throw $error;
        }
    }

    public static function delete(Db $db, Actor $actor, int $id): void
    {
        $document = self::get($db, $id);
        $db->transaction(static function () use ($db, $actor, $document): void {
            $db->run('DELETE FROM documents WHERE id = ?', [$document['id']]);
            Audit::record($db, $actor, 'DELETE', 'document', $document['id'],
                ['employee' => $document['code'], 'kind' => self::KINDS[$document['kind']] ?? $document['kind'], 'note' => $document['note']]);
        });
        if (is_file(self::path($document['file']))) {
            unlink(self::path($document['file']));
        }
    }
}
