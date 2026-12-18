<?php
declare(strict_types=1);

namespace ObedPrint\Services;

use ObedPrint\Core\Env;
use ObedPrint\Core\HttpException;
use ObedPrint\Core\Logger;
use ObedPrint\Core\ValidationException;

/**
 * Validates customer documents and keeps them in private storage (outside the web root).
 * Files are stored under random names with a neutral extension; the original name lives only in the database.
 */
final class UploadService
{
    /** extension => [allowed detected MIME types, content check] */
    public const TYPES = [
        'pdf'  => [['application/pdf'], 'pdf'],
        'docx' => [['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'], 'ooxml'],
        'xlsx' => [['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'], 'ooxml'],
        'pptx' => [['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'], 'ooxml'],
        'doc'  => [['application/msword', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/octet-stream', 'application/CDFV2'], 'ole'],
        'jpg'  => [['image/jpeg'], 'image'],
        'jpeg' => [['image/jpeg'], 'image'],
        'png'  => [['image/png'], 'image'],
    ];

    public static function storageDir(): string
    {
        $dir = Env::get('UPLOAD_DIR', APP_ROOT . '/storage/uploads');
        return rtrim($dir, '/\\');
    }

    /**
     * @return array{ext:string,mime:string,size:int,sha256:string,original_name:string}
     * @throws ValidationException
     */
    public static function validate(string $tmpPath, string $originalName, int $size, array $allowedExt, int $maxBytes): array
    {
        $fail = static fn (string $m) => throw new ValidationException(['file' => $m]);
        if ($size <= 0 || !is_file($tmpPath) || filesize($tmpPath) === 0) {
            $fail('The uploaded file is empty.');
        }
        if ($size > $maxBytes || filesize($tmpPath) > $maxBytes) {
            $fail('The file is too large. Maximum size is ' . round($maxBytes / 1048576, 1) . ' MB.');
        }
        $name = basename(str_replace('\\', '/', $originalName));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $allowedExt, true) || !isset(self::TYPES[$ext])) {
            $fail('This file type is not accepted. Allowed types: ' . strtoupper(implode(', ', $allowedExt)) . '.');
        }
        // Reject files that smuggle another extension (e.g. shell.php.pdf) in the name.
        if (preg_match('/\.(php\d?|phtml|phar|exe|js|sh|bat|cmd|html?|svg)(\.|$)/i', $name)) {
            $fail('This file name is not accepted.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);
        [$mimes, $check] = self::TYPES[$ext];
        if (!in_array($mime, $mimes, true)) {
            $fail('The file content does not match its type (.' . $ext . ').');
        }
        $head = (string) file_get_contents($tmpPath, false, null, 0, 8);
        $ok = match ($check) {
            'pdf' => str_starts_with($head, '%PDF-'),
            'ooxml' => str_starts_with($head, "PK\x03\x04") && self::zipHasEntry($tmpPath, '[Content_Types].xml'),
            'ole' => str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
            'image' => @getimagesize($tmpPath) !== false,
            default => false,
        };
        if (!$ok) {
            $fail('The file appears to be damaged or is not a valid .' . $ext . ' document.');
        }
        return [
            'ext' => $ext, 'mime' => $mime === 'application/octet-stream' || $mime === 'application/zip' ? self::TYPES[$ext][0][0] : $mime,
            'size' => filesize($tmpPath), 'sha256' => hash_file('sha256', $tmpPath), 'original_name' => mb_substr($name, 0, 255),
        ];
    }

    private static function zipHasEntry(string $path, string $entry): bool
    {
        if (!class_exists(\ZipArchive::class)) {
            return true; // signature already checked; zip extension not available on this host
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $has = $zip->locateName($entry) !== false;
        $zip->close();
        return $has;
    }

    /** Moves the validated temp file into private storage and returns the stored (relative) name. */
    public static function store(string $tmpPath, bool $isHttpUpload = true): string
    {
        $sub = gmdate('Y') . '/' . gmdate('m');
        $dir = self::storageDir() . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            Logger::error('Upload directory is not writable', ['dir' => $dir]);
            throw new HttpException(500, 'File storage is not available. Please contact the shop.');
        }
        $stored = $sub . '/' . bin2hex(random_bytes(16)) . '.dat';
        $dest = self::storageDir() . '/' . $stored;
        $moved = $isHttpUpload ? move_uploaded_file($tmpPath, $dest) : copy($tmpPath, $dest);
        if (!$moved) {
            Logger::error('Failed to move uploaded file', ['dest' => $dest]);
            throw new HttpException(500, 'The file could not be saved. Please try again.');
        }
        @chmod($dest, 0640);
        return $stored;
    }

    public static function delete(string $stored): void
    {
        $path = self::resolve($stored);
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }

    /** Resolves a stored name to an absolute path, refusing anything that escapes the storage directory. */
    public static function resolve(string $stored): ?string
    {
        if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.dat$#', $stored)) {
            return null;
        }
        return self::storageDir() . '/' . $stored;
    }

    /** Streams a stored file as an attachment (authorisation must already have been checked by the caller). */
    public static function stream(array $row): never
    {
        $path = self::resolve((string) $row['stored_name']);
        if ($path === null || !is_file($path)) {
            throw new HttpException(404, 'The file is no longer available.');
        }
        $safeName = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $row['original_name']) ?: 'document';
        header_remove('Content-Security-Policy');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Type: ' . ($row['mime_type'] ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }
}
