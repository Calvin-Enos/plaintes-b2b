<?php

namespace App\Support;

final class PgBytea
{
    public static function encode(string $binary): string
    {
        return '\\x'.bin2hex($binary);
    }

    public static function decode(mixed $value): string
    {
        if (is_resource($value)) {
            $meta = stream_get_meta_data($value);
            if (($meta['seekable'] ?? false) === true) {
                rewind($value);
            }
            $contents = stream_get_contents($value);
            $value = $contents === false ? '' : $contents;
        }

        $value = (string) $value;
        if (str_starts_with($value, '\\x')) {
            $decoded = hex2bin(substr($value, 2));

            return $decoded === false ? '' : $decoded;
        }

        return $value;
    }
}
