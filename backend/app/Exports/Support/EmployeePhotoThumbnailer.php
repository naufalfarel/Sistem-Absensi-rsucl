<?php

namespace App\Exports\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Mengelola resolusi path foto profil, pembuatan thumbnail ringan via PHP GD
 * agar ukuran file Excel tetap kecil & orientasi EXIF tepat, serta pembersihan
 * file sementara setelah proses ekspor selesai.
 */
class EmployeePhotoThumbnailer
{
    /** @var array<int, string> */
    private array $tempFiles = [];

    /** @var array<string, ?array{path: string, width: int, height: int}> */
    private array $thumbnailCache = [];

    /** @var array<string, ?array{path: string, ext: string, original?: bool}> */
    private array $printCache = [];

    /**
     * Mencari lokasi file gambar asli di public storage (baik produksi maupun fake disk test).
     */
    public function resolveSourcePath(?string $storedProfilePicture): ?string
    {
        if (!$storedProfilePicture) {
            return null;
        }

        $urlPath = parse_url($storedProfilePicture, PHP_URL_PATH) ?: $storedProfilePicture;
        $relativePublicPath = ltrim(str_replace('/storage/', '', $urlPath), '/');

        if ($relativePublicPath !== '' && Storage::disk('public')->exists($relativePublicPath)) {
            $diskPath = Storage::disk('public')->path($relativePublicPath);
            if (is_file($diskPath) && is_readable($diskPath)) {
                return $diskPath;
            }
        }

        $candidates = [
            storage_path('app/public/' . $relativePublicPath),
            public_path(ltrim($urlPath, '/')),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate && is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Membuat thumbnail JPEG ringan (maks. 120x120 px) siap semat di PhpSpreadsheet Drawing.
     * Otomatis mengonversi PNG/WEBP/GIF/BMP -> JPEG & menyesuaikan orientasi EXIF kamera.
     *
     * @return ?array{path: string, width: int, height: int}
     */
    public function buildThumbnail(?string $storedProfilePicture, int $maxSize = 120): ?array
    {
        $sourcePath = $this->resolveSourcePath($storedProfilePicture);
        if (!$sourcePath) {
            return null;
        }

        $cacheKey = $sourcePath . '|' . $maxSize;
        if (array_key_exists($cacheKey, $this->thumbnailCache)) {
            return $this->thumbnailCache[$cacheKey];
        }

        $imageInfo = @getimagesize($sourcePath);
        if (!$imageInfo || empty($imageInfo[0]) || empty($imageInfo[1])) {
            return $this->thumbnailCache[$cacheKey] = null;
        }

        $imageType = $imageInfo[2];
        $sourceImg = $this->createImageResource($sourcePath, $imageType);
        if (!$sourceImg) {
            return $this->thumbnailCache[$cacheKey] = null;
        }

        if ($imageType === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $sourceImg = $this->applyExifOrientation($sourceImg, $sourcePath);
        }

        $srcW = imagesx($sourceImg);
        $srcH = imagesy($sourceImg);
        if ($srcW <= 0 || $srcH <= 0) {
            imagedestroy($sourceImg);
            return $this->thumbnailCache[$cacheKey] = null;
        }

        $ratio = min($maxSize / $srcW, $maxSize / $srcH, 1);
        $targetW = max(1, (int) round($srcW * $ratio));
        $targetH = max(1, (int) round($srcH * $ratio));

        $canvas = imagecreatetruecolor($targetW, $targetH);
        if (!$canvas) {
            imagedestroy($sourceImg);
            return $this->thumbnailCache[$cacheKey] = null;
        }

        // Latar putih agar foto PNG/WEBP transparan tetap bersih di sel Excel
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagecopyresampled($canvas, $sourceImg, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);
        imagedestroy($sourceImg);

        $tempDir = storage_path('app/temp_exports');
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }

        $thumbPath = $tempDir . DIRECTORY_SEPARATOR . 'emp_photo_' . uniqid('', true) . '.jpg';
        $saved = @imagejpeg($canvas, $thumbPath, 85);
        imagedestroy($canvas);

        if (!$saved || !is_file($thumbPath)) {
            return $this->thumbnailCache[$cacheKey] = null;
        }

        $this->tempFiles[] = $thumbPath;

        return $this->thumbnailCache[$cacheKey] = [
            'path'   => $thumbPath,
            'width'  => $targetW,
            'height' => $targetH,
        ];
    }

    /**
     * Menyiapkan foto resolusi penuh siap cetak ID Card (CorelDraw / Photoshop / Canva / percetakan).
     * - PNG atau JPEG dengan orientasi normal dikembalikan langsung tanpa penurunan kualitas.
     * - WEBP / GIF / BMP atau JPEG dengan rotasi EXIF diproses ulang pada kualitas 95% (full resolution).
     *
     * @return ?array{path: string, ext: string, original?: bool}
     */
    public function preparePrintReadyFile(?string $storedProfilePicture): ?array
    {
        $sourcePath = $this->resolveSourcePath($storedProfilePicture);
        if (!$sourcePath) {
            return null;
        }

        if (array_key_exists($sourcePath, $this->printCache)) {
            return $this->printCache[$sourcePath];
        }

        $imageInfo = @getimagesize($sourcePath);
        if (!$imageInfo || empty($imageInfo[0]) || empty($imageInfo[1])) {
            return $this->printCache[$sourcePath] = null;
        }

        $imageType = $imageInfo[2];

        if ($imageType === IMAGETYPE_PNG) {
            return $this->printCache[$sourcePath] = ['path' => $sourcePath, 'ext' => 'png'];
        }

        $needsExifRotation = false;
        if ($imageType === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($sourcePath);
            $orientation = (int) ($exif['Orientation'] ?? 1);
            $needsExifRotation = in_array($orientation, [3, 6, 8], true);
        }

        if ($imageType === IMAGETYPE_JPEG && !$needsExifRotation) {
            return $this->printCache[$sourcePath] = ['path' => $sourcePath, 'ext' => 'jpg'];
        }

        // Dua bitmap HD (sumber dan hasil rotasi/konversi) bisa melampaui batas PHP.
        // Dalam hal itu simpan foto asli utuh dan beri catatan pada indeks.
        $ext = match ($imageType) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_BMP => 'bmp',
            default => null,
        };
        if (!$ext) {
            return null;
        }
        $original = ['path' => $sourcePath, 'ext' => $ext, 'original' => true];
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        $estimated = $imageInfo[0] * $imageInfo[1] * 12 + 16 * 1024 * 1024;
        if (!extension_loaded('gd') || ($limit > 0 && $estimated > $limit - memory_get_usage(true))) {
            return $original;
        }

        $sourceImg = $this->createImageResource($sourcePath, $imageType);
        if (!$sourceImg) {
            return $original;
        }

        if ($imageType === IMAGETYPE_JPEG && $needsExifRotation) {
            $sourceImg = $this->applyExifOrientation($sourceImg, $sourcePath);
        }

        if ($imageType === IMAGETYPE_JPEG) {
            $canvas = $sourceImg;
        } else {
            $w = imagesx($sourceImg);
            $h = imagesy($sourceImg);
            $canvas = imagecreatetruecolor($w, $h);
            if (!$canvas) {
                return $original;
            }
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);
            imagecopy($canvas, $sourceImg, 0, 0, 0, 0, $w, $h);
        }
        unset($sourceImg);

        $tempDir = storage_path('app/temp_exports');
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }

        $outPath = $tempDir . DIRECTORY_SEPARATOR . 'print_photo_' . uniqid('', true) . '.jpg';
        $saved = @imagejpeg($canvas, $outPath, 95);
        imagedestroy($canvas);

        if (!$saved || !is_file($outPath) || filesize($outPath) === 0) {
            @unlink($outPath);
            return $original;
        }

        $this->tempFiles[] = $outPath;

        return $this->printCache[$sourcePath] = [
            'path' => $outPath,
            'ext'  => 'jpg',
        ];
    }

    /**
     * Menghapus seluruh file thumbnail sementara dari disk.
     */
    public function cleanup(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        $this->thumbnailCache = [];
        $this->printCache = [];
    }

    private function createImageResource(string $path, int $imageType): ?\GdImage
    {
        $resource = match ($imageType) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG  => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            IMAGETYPE_GIF  => @imagecreatefromgif($path),
            IMAGETYPE_BMP  => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false,
            default        => false,
        };

        return $resource instanceof \GdImage ? $resource : null;
    }

    private function applyExifOrientation(\GdImage $img, string $path): \GdImage
    {
        $exif = @exif_read_data($path);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $img;
        }

        $rotated = @imagerotate($img, $angle, 0);
        if ($rotated instanceof \GdImage) {
            imagedestroy($img);
            return $rotated;
        }

        return $img;
    }
}
