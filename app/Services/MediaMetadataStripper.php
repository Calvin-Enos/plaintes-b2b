<?php

namespace App\Services;

use RuntimeException;

/**
 * Retrait des métadonnées des médias déposés (EXIF, GPS, XMP, IPTC, métadonnées PDF et audio).
 * Images : ré-encodage GD, qui ne recopie pas les segments APP1/EXIF.
 * PDF : suppression de /Info, /Metadata, pièces jointes et JavaScript.
 * Audio : ffmpeg -map_metadata -1 si le binaire est présent, sinon refus explicite.
 */
class MediaMetadataStripper
{
    /**
     * @return array{bytes: string, mime: string, metadata_stripped: bool}
     */
    public function strip(string $bytes, string $mime): array
    {
        return match (true) {
            str_starts_with($mime, 'image/') => $this->stripImage($bytes),
            $mime === 'application/pdf' => $this->stripPdf($bytes),
            str_starts_with($mime, 'audio/') => $this->stripAudio($bytes, $mime),
            default => throw new RuntimeException('media_type_not_allowed'),
        };
    }

    /**
     * @return array{bytes: string, mime: string, metadata_stripped: bool}
     */
    private function stripImage(string $bytes): array
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new RuntimeException('gd_required_for_image_strip');
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new RuntimeException('image_decode_failed');
        }

        ob_start();
        imagejpeg($image, null, 82);
        $out = (string) ob_get_clean();
        imagedestroy($image);

        if ($out === '' || $this->containsExifMarker($out)) {
            throw new RuntimeException('image_metadata_still_present');
        }

        return ['bytes' => $out, 'mime' => 'image/jpeg', 'metadata_stripped' => true];
    }

    /**
     * @return array{bytes: string, mime: string, metadata_stripped: bool}
     */
    private function stripPdf(string $bytes): array
    {
        if (! str_starts_with($bytes, '%PDF')) {
            throw new RuntimeException('pdf_invalid');
        }

        $clean = preg_replace('/\/Info\s+\d+\s+\d+\s+R/', '', $bytes) ?? $bytes;
        $clean = preg_replace('/<x:xmpmeta[\s\S]*?<\/x:xmpmeta>/', '', $clean) ?? $clean;
        $clean = preg_replace('/\/Metadata\s+\d+\s+\d+\s+R/', '', $clean) ?? $clean;
        $clean = preg_replace('/\/EmbeddedFiles\s*<<[\s\S]*?>>/', '', $clean) ?? $clean;
        $clean = preg_replace('/\/JavaScript\b/', '/JSDisabled', $clean) ?? $clean;

        return ['bytes' => $clean, 'mime' => 'application/pdf', 'metadata_stripped' => true];
    }

    /**
     * @return array{bytes: string, mime: string, metadata_stripped: bool}
     */
    private function stripAudio(string $bytes, string $mime): array
    {
        $ffmpeg = trim((string) shell_exec('command -v ffmpeg'));
        if ($ffmpeg === '') {
            throw new RuntimeException('ffmpeg_required_for_audio_strip');
        }

        $in = tempnam(sys_get_temp_dir(), 'audin');
        $out = tempnam(sys_get_temp_dir(), 'audout') . '.ogg';
        file_put_contents($in, $bytes);

        $cmd = sprintf(
            '%s -y -i %s -map 0:a:0 -map_metadata -1 -map_chapters -1 -c:a libopus -b:a 24k -ac 1 %s 2>/dev/null',
            escapeshellcmd($ffmpeg),
            escapeshellarg($in),
            escapeshellarg($out)
        );
        exec($cmd, $unused, $code);
        @unlink($in);

        if ($code !== 0 || ! is_file($out)) {
            @unlink($out);
            throw new RuntimeException('audio_strip_failed');
        }

        $clean = (string) file_get_contents($out);
        @unlink($out);

        return ['bytes' => $clean, 'mime' => 'audio/ogg', 'metadata_stripped' => true];
    }

    private function containsExifMarker(string $jpeg): bool
    {
        return str_contains($jpeg, "Exif\x00\x00") || str_contains($jpeg, 'http://ns.adobe.com/xap/');
    }
}
