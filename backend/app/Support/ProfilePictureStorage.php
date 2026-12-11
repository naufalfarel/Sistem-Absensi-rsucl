<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Helper terpusat untuk validasi, decoding, dan penyimpanan foto profil.
 *
 * Memastikan seluruh endpoint foto profil memberlakukan batas maksimal 2 MB
 * serta memvalidasi format gambar yang diizinkan secara konsisten.
 */
class ProfilePictureStorage
{
    public const MAX_BYTES = 2 * 1024 * 1024; // 2 MB

    public const DEFAULT_ALLOWED_TYPES = ['jpg', 'jpeg', 'png'];

    /**
     * Memvalidasi data URI Base64 dan menyimpannya ke disk public/profiles.
     *
     * @param  string  $dataUri
     * @param  string  $prefix
     * @param  array<int, string>  $allowedTypes
     * @param  int  $maxBytes
     * @return array{success: bool, path: ?string, message: ?string}
     */
    public static function decodeAndStoreBase64(
        string $dataUri,
        string $prefix,
        array $allowedTypes = self::DEFAULT_ALLOWED_TYPES,
        int $maxBytes = self::MAX_BYTES
    ): array {
        if (!preg_match('/^data:image\/([a-zA-Z0-9+.-]+);base64,/', $dataUri, $matches)) {
            return [
                'success' => false,
                'path'    => null,
                'message' => 'Format data foto tidak valid. Silakan unggah ulang.',
            ];
        }

        $type = strtolower($matches[1]);
        if (!in_array($type, $allowedTypes, true)) {
            $labels = array_values(array_unique(array_map('strtoupper', $allowedTypes)));
            if (count($labels) > 1) {
                $last = array_pop($labels);
                $allowedLabel = implode(', ', $labels) . ', atau ' . $last;
            } else {
                $allowedLabel = $labels[0] ?? 'JPG/PNG';
            }

            return [
                'success' => false,
                'path'    => null,
                'message' => "Format foto tidak didukung. Gunakan {$allowedLabel}.",
            ];
        }

        $commaPos = strpos($dataUri, ',');
        $rawBase64 = $commaPos !== false ? substr($dataUri, $commaPos + 1) : '';
        $decoded = base64_decode($rawBase64, true);

        if ($decoded === false || $decoded === '') {
            return [
                'success' => false,
                'path'    => null,
                'message' => 'File foto tidak valid atau rusak. Silakan unggah ulang.',
            ];
        }

        if (strlen($decoded) > $maxBytes) {
            $maxMb = (int) round($maxBytes / (1024 * 1024));
            return [
                'success' => false,
                'path'    => null,
                'message' => "Ukuran foto profil maksimal {$maxMb}MB. Silakan kompres atau pilih foto lain.",
            ];
        }

        $fileName = $prefix . '_' . uniqid() . '_' . time() . '.' . $type;
        Storage::disk('public')->put('profiles/' . $fileName, $decoded);

        return [
            'success' => true,
            'path'    => '/storage/profiles/' . $fileName,
            'message' => null,
        ];
    }

    /**
     * Menghapus file foto profil lama milik user agar storage tidak menumpuk.
     * Hanya menghapus file dengan pola nama milik user sendiri (`profile_{userId}_...`).
     */
    public static function deleteOwnedUserProfileFile(?string $storedPath, int $userId): void
    {
        if (!$storedPath) {
            return;
        }

        $expectedPrefix = '/storage/profiles/profile_' . $userId . '_';
        if (!str_starts_with($storedPath, $expectedPrefix)) {
            return;
        }

        $relativePath = ltrim(str_replace('/storage/', '', $storedPath), '/');
        if ($relativePath !== '' && Storage::disk('public')->exists($relativePath)) {
            Storage::disk('public')->delete($relativePath);
        }
    }
}
