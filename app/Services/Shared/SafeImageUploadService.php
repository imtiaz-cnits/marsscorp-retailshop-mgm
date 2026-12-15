<?php

namespace App\Services\Shared;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class SafeImageUploadService
{
    private const IMAGE_MIME_TO_EXTENSIONS = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'image/gif' => ['gif'],
    ];

    private const PDF_MIME_TO_EXTENSIONS = [
        'application/pdf' => ['pdf'],
    ];

    /**
     * Store a validated uploaded image/document inside public/uploads/{folder}
     * using real MIME verification and sanitized random filenames (prevents RCE/SVG XSS).
     */
    public function store(UploadedFile|TemporaryUploadedFile $file, string $folder, ?string $oldPath = null, bool $allowPdf = false): string
    {
        $allowedMap = $allowPdf
            ? array_merge(self::IMAGE_MIME_TO_EXTENSIONS, self::PDF_MIME_TO_EXTENSIONS)
            : self::IMAGE_MIME_TO_EXTENSIONS;

        $realPath = $file->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new InvalidArgumentException('Uploaded file is not readable on disk.');
        }

        // Inspect actual file bytes via finfo::buffer() (never trust filename-derived MIME guesses alone,
        // and avoid Windows open-handle locks on tmpfile()-backed uploads).
        $bytes = $this->readFileBytes($file, $realPath);
        if ($bytes === '') {
            throw new InvalidArgumentException('Uploaded file is empty or unreadable.');
        }

        $finfoMime = '';
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $finfoMime = strtolower(trim((string) ($finfo->buffer($bytes) ?: '')));
        }
        $detectedMime = $finfoMime !== ''
            ? $finfoMime
            : strtolower(trim((string) ($file->getMimeType() ?? '')));

        if ($detectedMime === '' || ! array_key_exists($detectedMime, $allowedMap)) {
            throw new InvalidArgumentException("Unsupported or disallowed file MIME type: {$detectedMime}");
        }

        // For non-PDF uploads, additionally verify valid raster image headers from actual bytes.
        if ($detectedMime !== 'application/pdf' && @getimagesizefromstring($bytes) === false) {
            throw new InvalidArgumentException("File content failed raster image verification (MIME: {$detectedMime}).");
        }

        $clientExt = strtolower(trim((string) ($file->getClientOriginalExtension() ?: $file->guessExtension() ?: '')));
        $validExtensionsForMime = $allowedMap[$detectedMime];

        // Reject disguised extensions (e.g. .php / .phtml / .svg renamed or mismatched MIME)
        if ($clientExt !== '' && ! in_array($clientExt, $validExtensionsForMime, true)) {
            // Allow jpeg <-> jpg equivalence only; block mismatches like .svg/.php/.html
            throw new InvalidArgumentException("File extension .{$clientExt} does not match detected MIME type {$detectedMime}.");
        }

        $ext = $clientExt !== '' ? $clientExt : $validExtensionsForMime[0];

        $safeFolder = strtolower(trim(preg_replace('/[^a-zA-Z0-9_-]/', '', $folder), '/'));
        if ($safeFolder === '') {
            throw new InvalidArgumentException('Upload destination folder cannot be empty.');
        }

        $targetDir = public_path("uploads/{$safeFolder}");
        if (! is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filename = time().'-'.Str::random(10).'.'.$ext;
        $relativePath = "uploads/{$safeFolder}/{$filename}";

        if ($file instanceof TemporaryUploadedFile) {
            copy($file->getRealPath(), $targetDir.DIRECTORY_SEPARATOR.$filename);
        } else {
            $file->move($targetDir, $filename);
        }

        if ($oldPath) {
            $this->delete($oldPath);
        }

        return $relativePath;
    }

    /**
     * Safely delete an uploaded file under public/uploads/ (handles leading slashes and Linux case fallback).
     */
    public function delete(?string $relativePath): void
    {
        $resolved = self::resolvePublicPath($relativePath);
        if ($resolved === null) {
            return;
        }

        $uploadsRoot = realpath(public_path('uploads'));
        $fullPath = realpath(public_path($resolved));

        if (
            $fullPath
            && $uploadsRoot
            && str_starts_with($fullPath, $uploadsRoot.DIRECTORY_SEPARATOR)
            && is_file($fullPath)
        ) {
            @unlink($fullPath);
        }
    }

    /**
     * Resolve a stored relative path under public/uploads/ on disk, handling leading slashes
     * and Linux ext4 case-sensitivity fallback between legacy `uploads/Product-img/` and `uploads/product-img/`.
     */
    public static function resolvePublicPath(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $normalized = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($normalized === '' || ! str_starts_with(strtolower($normalized), 'uploads/')) {
            return null;
        }

        if (str_contains($normalized, '..')) {
            return null;
        }

        if (is_file(public_path($normalized))) {
            return $normalized;
        }

        // Legacy Linux case-sensitivity fallback: DB stores `uploads/product-img/...` while disk holds `uploads/Product-img/...`
        if (str_starts_with($normalized, 'uploads/product-img/')) {
            $alt = 'uploads/Product-img/'.substr($normalized, strlen('uploads/product-img/'));
            if (is_file(public_path($alt))) {
                return $alt;
            }
        } elseif (str_starts_with($normalized, 'uploads/Product-img/')) {
            $alt = 'uploads/product-img/'.substr($normalized, strlen('uploads/Product-img/'));
            if (is_file(public_path($alt))) {
                return $alt;
            }
        }

        return null;
    }

    /**
     * Return a browser-safe URL for a stored upload path (or $fallback if missing).
     */
    public static function publicUrl(?string $path, ?string $fallback = null): ?string
    {
        $resolved = self::resolvePublicPath($path);

        return $resolved !== null ? asset($resolved) : $fallback;
    }

    /**
     * Read raw bytes from an uploaded file across real HTTP uploads, Livewire TemporaryUploadedFile,
     * and Windows tmpfile()-backed testing fakes without triggering open-handle locks.
     */
    private function readFileBytes(UploadedFile|TemporaryUploadedFile $file, string $realPath): string
    {
        $raw = @file_get_contents($realPath);
        if (is_string($raw) && $raw !== '') {
            return $raw;
        }

        if (property_exists($file, 'tempFile') && is_resource($file->tempFile)) {
            @rewind($file->tempFile);
            $streamData = @stream_get_contents($file->tempFile);
            @rewind($file->tempFile);
            if (is_string($streamData) && $streamData !== '') {
                return $streamData;
            }
        }

        if (method_exists($file, 'getContent')) {
            try {
                $content = $file->getContent();
                if (is_string($content) && $content !== '') {
                    return $content;
                }
            } catch (\Throwable) {
                // Fall through to empty string
            }
        }

        return '';
    }
}
