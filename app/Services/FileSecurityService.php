<?php

namespace App\Services;

use App\Models\FileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Service for file content security validation.
 * Provides malware scanning, content validation, and security checks.
 */
class FileSecurityService
{
    public function __construct(
        private ClamAvService $clamAv = new ClamAvService()
    ) {}

    /**
     * Dangerous file extensions that should be blocked.
     */
    private const DANGEROUS_EXTENSIONS = [
        'exe', 'bat', 'cmd', 'com', 'pif', 'scr', 'vbs', 'js', 'jar',
        'php', 'phtml', 'phar', 'phps', 'pht',
        'asp', 'aspx', 'jsp', 'pl', 'py', 'rb', 'sh', 'ps1',
        'msi', 'deb', 'rpm', 'dmg', 'pkg', 'app',
        'shtml', 'htaccess', 'htpasswd',
        'hta', 'lnk', 'wsf', 'vbe', 'jse',
    ];

    /**
     * Office formats that exist to carry macros.
     */
    private const MACRO_EXTENSIONS = [
        'docm', 'dotm', 'xlsm', 'xltm', 'xlam', 'pptm', 'potm', 'ppsm', 'ppam', 'sldm',
    ];

    /**
     * ZIP-based formats. These must be readable as a ZIP, or they can't be checked.
     */
    private const ZIP_EXTENSIONS = ['zip', 'docx', 'xlsx', 'pptx', 'xlsb', 'epub', 'odt', 'ods', 'odp'];

    private const MACRO_MESSAGE = 'Office files with macros are not allowed. Save a copy without macros (for example as .docx or .xlsx) and upload that instead.';

    /**
     * File signatures (magic bytes, as hex) that are blocked whatever the extension.
     *
     * Don't add ZIP (504B0304), PDF (25504446) or OLE (D0CF11E0) here: that blocks
     * every PDF, EPUB and Office document, which clients need to send. Scanning
     * those for malware is ClamAV's job.
     */
    private const BLOCKED_SIGNATURES = [
        '4D5A' => 'Windows program',
    ];

    /**
     * Maximum file size for content scanning (in bytes).
     */
    private const MAX_SCAN_SIZE = 50 * 1024 * 1024; // 50MB

    /**
     * Validate file security before processing.
     */
    public function validateFileUpload(UploadedFile $file): array
    {
        $violations = [];

        // Check file extension
        $extension = strtolower($file->getClientOriginalExtension());
        if (in_array($extension, self::DANGEROUS_EXTENSIONS)) {
            $violations[] = [
                'type' => 'dangerous_extension',
                'message' => "File extension '{$extension}' is not allowed for security reasons",
                'severity' => 'high'
            ];
        }

        if (in_array($extension, self::MACRO_EXTENSIONS)) {
            $violations[] = $this->macroViolation();
        } elseif ($containerViolation = $this->inspectContainer($file->getRealPath(), $extension)) {
            $violations[] = $containerViolation;
        }

        // Check MIME type consistency
        $declaredMime = $file->getMimeType();
        $detectedMime = $this->detectMimeType($file->getRealPath());
        
        if ($declaredMime !== $detectedMime) {
            $violations[] = [
                'type' => 'mime_mismatch',
                'message' => "File MIME type mismatch: declared '{$declaredMime}', detected '{$detectedMime}'",
                'severity' => 'high'
            ];
        }

        // Check file signature
        $signature = $this->getFileSignature($file->getRealPath());
        if ($blockedType = $this->blockedSignatureType($signature)) {
            $violations[] = [
                'type' => 'suspicious_signature',
                'message' => "File type is not allowed: {$blockedType}",
                'severity' => 'high'
            ];
        }

        // Check file size limits
        if ($file->getSize() > config('upload.limits.max_file_size', 5 * 1024 * 1024 * 1024)) {
            $violations[] = [
                'type' => 'size_exceeded',
                'message' => 'File size exceeds maximum allowed limit',
                'severity' => 'medium'
            ];
        }

        // Scan file content if small enough
        if ($file->getSize() <= self::MAX_SCAN_SIZE) {
            $contentViolations = $this->scanFileContent($file->getRealPath());
            $violations = array_merge($violations, $contentViolations);
        }

        // ClamAV virus scan (runs last since it's the most expensive check)
        if (empty($violations)) {
            $scanResult = $this->clamAv->scan($file->getRealPath());

            if (! $scanResult['clean']) {
                $violations[] = [
                    'type' => 'virus_detected',
                    'message' => 'The uploaded file failed security scanning and cannot be accepted.',
                    'severity' => 'critical',
                ];

                Log::warning('Virus detected in uploaded file', [
                    'original_name' => $file->getClientOriginalName(),
                    'virus' => $scanResult['virus'],
                    'size' => $file->getSize(),
                ]);
            }
        }

        if (! empty($violations)) {
            Log::warning('Upload rejected by security checks', [
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $declaredMime,
                'size' => $file->getSize(),
                'violations' => array_map(
                    fn (array $violation) => $violation['type'].': '.$violation['message'],
                    $violations
                ),
            ]);
        }

        return $violations;
    }

    /**
     * Validate existing file for security issues.
     */
    public function validateExistingFile(FileUpload $file): array
    {
        $violations = [];

        // Get file path
        $filePath = $this->getFilePath($file);
        if (!$filePath || !file_exists($filePath)) {
            return [
                [
                    'type' => 'file_not_found',
                    'message' => 'File not found for security validation',
                    'severity' => 'low'
                ]
            ];
        }

        // Check file extension
        $extension = strtolower(pathinfo($file->original_filename, PATHINFO_EXTENSION));
        if (in_array($extension, self::DANGEROUS_EXTENSIONS)) {
            $violations[] = [
                'type' => 'dangerous_extension',
                'message' => "File extension '{$extension}' is potentially dangerous",
                'severity' => 'high'
            ];
        }

        // Check file signature
        $signature = $this->getFileSignature($filePath);
        if ($blockedType = $this->blockedSignatureType($signature)) {
            $violations[] = [
                'type' => 'suspicious_signature',
                'message' => "File type is not allowed: {$blockedType}",
                'severity' => 'high'
            ];
        }

        // Scan file content if small enough
        if ($file->file_size <= self::MAX_SCAN_SIZE) {
            $contentViolations = $this->scanFileContent($filePath);
            $violations = array_merge($violations, $contentViolations);
        }

        return $violations;
    }

    /**
     * Detect MIME type using file content.
     */
    private function detectMimeType(string $filePath): string
    {
        if (function_exists('finfo_file')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mimeType = finfo_file($finfo, $filePath);
            finfo_close($finfo);
            return $mimeType ?: 'application/octet-stream';
        }

        return mime_content_type($filePath) ?: 'application/octet-stream';
    }

    /**
     * Get file signature (magic bytes).
     */
    private function getFileSignature(string $filePath): string
    {
        $handle = fopen($filePath, 'rb');
        if (!$handle) {
            return '';
        }

        $signature = bin2hex(fread($handle, 8));
        fclose($handle);

        return strtoupper($signature);
    }

    /**
     * Describe the blocked file type a signature belongs to, or null if it is allowed.
     */
    private function blockedSignatureType(string $signature): ?string
    {
        foreach (self::BLOCKED_SIGNATURES as $blockedSignature => $description) {
            if (str_starts_with($signature, $blockedSignature)) {
                return $description;
            }
        }

        return null;
    }

    /**
     * Look inside ZIP-based files (ZIP, DOCX, XLSX, EPUB...) and older Office files
     * for programs and macros. Only names are read, plus the small
     * Office content list, so ZIP bombs do no harm. ZIPs inside ZIPs are not opened.
     */
    private function inspectContainer(string $filePath, string $extension): ?array
    {
        $signature = $this->getFileSignature($filePath);

        if (str_starts_with($signature, 'D0CF11E0')) {
            // Older Office files keep macros in a stream with this name (UTF-16LE)
            return $this->fileContains($filePath, mb_convert_encoding('_VBA_PROJECT', 'UTF-16LE'))
                ? $this->macroViolation()
                : null;
        }

        // Try every file, because a ZIP can have other data in front of it
        $zip = new \ZipArchive;
        if ($zip->open($filePath, \ZipArchive::RDONLY) !== true) {
            return str_starts_with($signature, '504B0304') || in_array($extension, self::ZIP_EXTENSIONS)
                ? $this->unreadableViolation()
                : null;
        }

        try {
            if ($violation = $this->inspectOfficeContentTypes($zip, $extension)) {
                return $violation;
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $violation = $this->inspectZipEntry((string) $zip->getNameIndex($i), $extension);
                if ($violation) {
                    return $violation;
                }
            }
        } finally {
            $zip->close();
        }

        return null;
    }

    /**
     * Office finds macros through this list of parts, whatever the part is called,
     * so a renamed vbaProject.bin or an Excel 4 macro sheet still shows up here.
     */
    private function inspectOfficeContentTypes(\ZipArchive $zip, string $extension): ?array
    {
        $maxSize = 5 * 1024 * 1024;
        $indexes = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = ltrim(str_replace('\\', '/', (string) $zip->getNameIndex($i)), '/');
            if (strcasecmp($name, '[Content_Types].xml') === 0) {
                $indexes[] = $i;
            }
        }

        if ($indexes === []) {
            return in_array($extension, ['docx', 'xlsx', 'pptx', 'xlsb']) ? $this->unreadableViolation() : null;
        }

        // With two lists, Office might read a different one than we do
        $stat = count($indexes) === 1 ? $zip->statIndex($indexes[0]) : false;
        $contentTypes = $stat && $stat['size'] <= $maxSize ? $zip->getFromIndex($indexes[0], $maxSize) : false;

        // Removing null bytes makes this work for UTF-16 files too
        $contentTypes = str_replace("\0", '', (string) $contentTypes);

        // A DOCTYPE could define entities that hide the text we look for
        if ($contentTypes === '' || stripos($contentTypes, '<!DOCTYPE') !== false) {
            return $this->unreadableViolation();
        }

        // Decode references such as vba&#80;roject
        $contentTypes = html_entity_decode($contentTypes, ENT_QUOTES | ENT_XML1, 'UTF-8');

        return preg_match('/macroEnabled|vbaProject|macrosheet/i', $contentTypes)
            ? $this->macroViolation()
            : null;
    }

    private function inspectZipEntry(string $entryName, string $archiveExtension): ?array
    {
        $path = strtolower(str_replace('\\', '/', $entryName));
        // Windows ignores trailing dots and spaces, so "setup.exe." still runs
        $name = rtrim(basename($path), '. ');
        $extension = pathinfo($name, PATHINFO_EXTENSION);

        if ($name === 'vbaproject.bin' || in_array($extension, self::MACRO_EXTENSIONS)) {
            return $this->macroViolation();
        }

        // E-books may contain JavaScript, which only runs inside the reader
        if ($archiveExtension === 'epub' && $extension === 'js') {
            return null;
        }

        // A Mac program is a folder, so also look for "Name.app/" in the path
        if (in_array($extension, self::DANGEROUS_EXTENSIONS) || str_contains($path, '.app/')) {
            $shownName = mb_strimwidth(mb_scrub(basename(str_replace('\\', '/', $entryName))), 0, 80, '...');

            return [
                'type' => 'dangerous_archive_content',
                'message' => "Files that contain programs or scripts are not allowed. Remove '{$shownName}' and upload it again.",
                'severity' => 'high',
            ];
        }

        return null;
    }

    private function unreadableViolation(): array
    {
        return [
            'type' => 'unreadable_archive',
            'message' => 'This file is damaged or incomplete, so it could not be checked. Create it again and retry the upload.',
            'severity' => 'medium',
        ];
    }

    private function macroViolation(): array
    {
        return [
            'type' => 'office_macro',
            'message' => self::MACRO_MESSAGE,
            'severity' => 'high',
        ];
    }

    /**
     * Search a file of any size without loading it into memory.
     */
    private function fileContains(string $filePath, string $needle): bool
    {
        $handle = fopen($filePath, 'rb');
        if (! $handle) {
            return false;
        }

        $tail = '';
        $found = false;
        while (! $found && ! feof($handle)) {
            $block = $tail.fread($handle, 1024 * 1024);
            $found = str_contains($block, $needle);
            // Keep the end, in case the text is split between two blocks
            $tail = substr($block, -(strlen($needle) - 1));
        }
        fclose($handle);

        return $found;
    }

    /**
     * Scan file content for suspicious patterns.
     */
    private function scanFileContent(string $filePath): array
    {
        $violations = [];

        // Read file content (limited to prevent memory issues)
        $content = file_get_contents($filePath, false, null, 0, 1024 * 1024); // 1MB max
        if ($content === false) {
            return [];
        }

        // Check for suspicious patterns
        $suspiciousPatterns = [
            '/eval\s*\(/i' => 'Potential code injection (eval)',
            '/exec\s*\(/i' => 'Potential command execution',
            '/system\s*\(/i' => 'Potential system command',
            '/shell_exec\s*\(/i' => 'Potential shell execution',
            '/<script[^>]*>/i' => 'Potential XSS script tag',
            '/javascript:/i' => 'Potential JavaScript injection',
            '/vbscript:/i' => 'Potential VBScript injection',
            '/data:text\/html/i' => 'Potential HTML data URI',
        ];

        foreach ($suspiciousPatterns as $pattern => $description) {
            if (preg_match($pattern, $content)) {
                $violations[] = [
                    'type' => 'suspicious_content',
                    'message' => $description,
                    'severity' => 'medium'
                ];
            }
        }

        // Check for embedded executables
        if (strpos($content, 'MZ') === 0 || strpos($content, "\x4D\x5A") === 0) {
            $violations[] = [
                'type' => 'embedded_executable',
                'message' => 'File contains embedded executable code',
                'severity' => 'high'
            ];
        }

        return $violations;
    }

    /**
     * Get file path for existing file.
     */
    private function getFilePath(FileUpload $file): ?string
    {
        // Check local storage first
        $localPath = storage_path('app/public/uploads/' . $file->filename);
        if (file_exists($localPath)) {
            return $localPath;
        }

        // Check private storage
        $privatePath = storage_path('app/private/uploads/' . $file->filename);
        if (file_exists($privatePath)) {
            return $privatePath;
        }

        return null;
    }

    /**
     * Sanitize filename for security.
     */
    public function sanitizeFilename(string $filename): string
    {
        // Remove path traversal attempts
        $filename = basename($filename);
        
        // Remove or replace dangerous characters
        $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
        
        // Limit filename length
        if (strlen($filename) > 255) {
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            $name = pathinfo($filename, PATHINFO_FILENAME);
            $filename = substr($name, 0, 250 - strlen($extension)) . '.' . $extension;
        }

        return $filename;
    }

    /**
     * Check if file type is allowed for preview.
     */
    public function isPreviewSafe(string $mimeType): bool
    {
        $safeMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/svg+xml',
            'application/pdf',
            'text/plain',
            'text/csv',
            'text/html',
            'text/css',
            'text/javascript',
            'application/json',
            'application/xml',
        ];

        return in_array($mimeType, $safeMimeTypes);
    }
}