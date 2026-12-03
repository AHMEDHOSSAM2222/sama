<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;

/** Employee papers (PDF / JPG / PNG) kept in storage/documents, never inside the web root. */
final class DocumentService
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** Suggestions shown in the upload form (free text is allowed too). */
    public const CATEGORIES = [
        'National ID copy', 'Birth certificate', 'Qualification certificate', 'Military status', 'Criminal record',
        'Employment contract', 'Social insurance (Form 1)', 'Medical certificate', 'Personal photo', 'CV', 'Other',
    ];

    /** The real upload limit: 10 MB, or less when PHP's upload_max_filesize / post_max_size are lower. */
    public static function maxBytes(): int
    {
        $limit = self::MAX_BYTES;
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $v = trim((string) ini_get($key));
            if ($v === '' || $v === '0') {
                continue;
            }
            $n = (int) $v;
            $n *= match (strtolower(substr($v, -1))) { 'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1 };
            $limit = min($limit, $n);
        }
        return $limit;
    }

    public static function dir(): string
    {
        return rtrim((string) (App::config('storage_path') ?: BASE_PATH . '/storage'), '/\\') . '/documents';
    }

    /**
     * Stores a file and records it.
     *
     * @param string $tmpPath path of the uploaded (or local) file
     * @throws \DomainException
     */
    public static function store(int $employeeId, string $tmpPath, string $originalName, string $title, ?string $category, ?string $expiresOn, ?int $userId, bool $isUpload = true): int
    {
        $size = (int) @filesize($tmpPath);
        if ($size <= 0) {
            throw new \DomainException(__('Please choose a file.'));
        }
        if ($size > self::MAX_BYTES) {
            throw new \DomainException(__('The file is too large (maximum :n MB).', [':n' => self::MAX_BYTES / 1048576]));
        }
        [$ext, $mime] = self::detect($tmpPath);
        if ($ext === null) {
            throw new \DomainException(__('Only PDF, JPG and PNG files are allowed.'));
        }
        if ($expiresOn !== null && $expiresOn !== '' && !valid_date($expiresOn)) {
            throw new \DomainException(__('Enter a valid date.'));
        }
        $dir = self::dir() . '/' . $employeeId;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \DomainException(__('Cannot save the file: the storage folder is not writable.'));
        }
        $stored = bin2hex(random_bytes(16)) . '.' . $ext;
        $ok = $isUpload ? move_uploaded_file($tmpPath, "$dir/$stored") : copy($tmpPath, "$dir/$stored");
        if (!$ok) {
            throw new \DomainException(__('Cannot save the file: the storage folder is not writable.'));
        }
        $originalName = mb_substr(basename(str_replace('\\', '/', $originalName)), 0, 255) ?: "document.$ext";
        $title = trim($title) !== '' ? $title : pathinfo($originalName, PATHINFO_FILENAME);
        return DB::insert('employee_documents', [
            'employee_id' => $employeeId,
            'title' => mb_substr($title, 0, 160),
            'category' => $category !== null && trim($category) !== '' ? mb_substr(trim($category), 0, 80) : null,
            'original_name' => $originalName,
            'stored_name' => $stored,
            'mime' => $mime,
            'size' => $size,
            'expires_on' => $expiresOn ?: null,
            'uploaded_by' => $userId,
        ]);
    }

    public static function path(array $doc): string
    {
        return self::dir() . '/' . (int) $doc['employee_id'] . '/' . basename($doc['stored_name']);
    }

    public static function delete(array $doc): void
    {
        @unlink(self::path($doc));
        DB::run('DELETE FROM employee_documents WHERE id = ?', [$doc['id']]);
    }

    public static function deleteAllFor(int $employeeId): void
    {
        foreach (DB::all('SELECT * FROM employee_documents WHERE employee_id = ?', [$employeeId]) as $doc) {
            @unlink(self::path($doc));
        }
        @rmdir(self::dir() . '/' . $employeeId);
    }

    /** Checks the file content, not its name. @return array{0:?string,1:string} */
    public static function detect(string $path): array
    {
        $head = (string) file_get_contents($path, false, null, 0, 8);
        return match (true) {
            str_starts_with($head, '%PDF-') => ['pdf', 'application/pdf'],
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => ['png', 'image/png'],
            str_starts_with($head, "\xFF\xD8\xFF") => ['jpg', 'image/jpeg'],
            default => [null, ''],
        };
    }

    public static function uploadError(int $code): ?string
    {
        return match ($code) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => __('The file is too large (maximum :n MB).', [':n' => round(self::maxBytes() / 1048576, 1)]),
            UPLOAD_ERR_NO_FILE => __('Please choose a file.'),
            default => __('The upload failed. Please try again.'),
        };
    }
}
